<?php

namespace App\Notifications\Services;

use App\Notifications\Mail\EmailRateLimitExceeded;
use App\Notifications\Models\EmailLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Global, database-backed limit on outgoing e-mail (config `mail.max_per_hour`).
 *
 * Fixed hourly windows (clock hour, app timezone). A slot is reserved atomically
 * BEFORE the SMTP conversation with a conditional UPDATE
 * (`reserved = reserved + 1 WHERE reserved < limit`), which every engine executes
 * atomically under its row/database write lock, so concurrent workers or web
 * requests can never take more slots than the limit. No transaction stays open
 * during SMTP: reserve → commit → send → confirm/release.
 */
class EmailRateLimiter
{
    /** Reservations still "reserved" after this many minutes belong to an interrupted process. */
    public const STALE_AFTER_MINUTES = 15;

    public function limit(): int
    {
        return max(0, (int) config('mail.max_per_hour', 500));
    }

    public function currentWindowStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->startOfHour();
    }

    public function nextWindowStart(): CarbonImmutable
    {
        return $this->currentWindowStart()->addHour();
    }

    public function used(): int
    {
        return (int) DB::table('email_rate_limits')
            ->where('window_start', $this->currentWindowStart()->toDateTimeString())
            ->value('reserved');
    }

    public function remaining(): int
    {
        return max(0, $this->limit() - $this->used());
    }

    public function hasCapacity(): bool
    {
        return $this->remaining() > 0;
    }

    /**
     * Atomically take one slot of the current window and record the attempt.
     *
     * @param  array{organization_id?:?int,user_id?:?int,mailer?:string,type?:?string,subject?:?string,recipients?:?string,idempotency_key?:?string}  $meta
     *
     * @throws EmailRateLimitExceeded when the window is full (nothing is recorded)
     */
    public function reserve(array $meta): EmailLog
    {
        $limit = $this->limit();
        $window = $this->currentWindowStart();
        $windowKey = $window->toDateTimeString();

        $log = DB::transaction(function () use ($limit, $windowKey, $meta): ?EmailLog {
            $now = now();
            DB::table('email_rate_limits')->insertOrIgnore([
                'window_start' => $windowKey, 'reserved' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $taken = DB::table('email_rate_limits')
                ->where('window_start', $windowKey)
                ->where('reserved', '<', $limit)
                ->update(['reserved' => DB::raw('reserved + 1'), 'updated_at' => $now]);

            if ($taken !== 1) {
                return null;
            }

            return EmailLog::query()->create([
                'organization_id' => $meta['organization_id'] ?? null,
                'user_id' => $meta['user_id'] ?? null,
                'mailer' => $meta['mailer'] ?? (string) config('mail.default'),
                'type' => $meta['type'] ?? null,
                'subject' => isset($meta['subject']) ? mb_substr((string) $meta['subject'], 0, 255) : null,
                'recipients' => $meta['recipients'] ?? null,
                'idempotency_key' => $meta['idempotency_key'] ?? null,
                'status' => EmailLog::STATUS_RESERVED,
                'counted' => true,
                'window_start' => $windowKey,
            ]);
        });

        if (! $log) {
            Log::warning('email.rate_limit.reached', [
                'limit' => $limit, 'window_start' => $windowKey, 'type' => $meta['type'] ?? null,
                'organization_id' => $meta['organization_id'] ?? null,
            ]);

            throw new EmailRateLimitExceeded($window->addHour(), $limit);
        }

        return $log;
    }

    /** SMTP accepted the message. */
    public function confirm(EmailLog $log, ?string $messageId = null): void
    {
        $log->forceFill(['status' => EmailLog::STATUS_SENT, 'message_id' => $messageId, 'sent_at' => now(), 'error' => null])->save();

        Log::info('email.sent', ['email_log_id' => $log->id, 'organization_id' => $log->organization_id, 'type' => $log->type, 'mailer' => $log->mailer]);
    }

    /**
     * The server definitively refused the message (or no connection was made):
     * mark it failed and give the slot back. Idempotent — a slot is returned once.
     */
    public function release(EmailLog $log, Throwable $error): void
    {
        DB::transaction(function () use ($log, $error): void {
            $released = EmailLog::query()->whereKey($log->id)->where('counted', true)
                ->update(['status' => EmailLog::STATUS_FAILED, 'counted' => false, 'error' => $this->errorText($error), 'updated_at' => now()]);

            if ($released === 1 && $log->window_start) {
                DB::table('email_rate_limits')
                    ->where('window_start', $log->window_start->toDateTimeString())
                    ->where('reserved', '>', 0)
                    ->update(['reserved' => DB::raw('reserved - 1'), 'updated_at' => now()]);
            }
        });
        $log->refresh();

        Log::error('email.failed', ['email_log_id' => $log->id, 'organization_id' => $log->organization_id, 'type' => $log->type, 'error' => $this->errorText($error), 'slot_released' => true]);
    }

    /**
     * The SMTP conversation broke at a point where the server may already have
     * accepted the message: keep the slot (never risk exceeding the limit).
     */
    public function markUncertain(EmailLog $log, Throwable $error): void
    {
        $log->forceFill(['status' => EmailLog::STATUS_UNCERTAIN, 'error' => $this->errorText($error)])->save();

        Log::error('email.failed', ['email_log_id' => $log->id, 'organization_id' => $log->organization_id, 'type' => $log->type, 'error' => $this->errorText($error), 'slot_released' => false]);
    }

    /** An identical message (same idempotency key) was already sent. Does not use a slot. */
    public function alreadySent(?string $idempotencyKey): bool
    {
        return $idempotencyKey !== null && EmailLog::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', EmailLog::STATUS_SENT)
            ->exists();
    }

    public function recordDuplicate(array $meta): void
    {
        EmailLog::query()->create([
            'organization_id' => $meta['organization_id'] ?? null,
            'user_id' => $meta['user_id'] ?? null,
            'mailer' => $meta['mailer'] ?? (string) config('mail.default'),
            'type' => $meta['type'] ?? null,
            'subject' => isset($meta['subject']) ? mb_substr((string) $meta['subject'], 0, 255) : null,
            'recipients' => $meta['recipients'] ?? null,
            'idempotency_key' => $meta['idempotency_key'] ?? null,
            'status' => EmailLog::STATUS_DUPLICATE,
            'counted' => false,
        ]);

        Log::notice('email.duplicate_skipped', ['idempotency_key' => $meta['idempotency_key'] ?? null, 'type' => $meta['type'] ?? null]);
    }

    /**
     * Reservations left "reserved" by a killed process: their outcome is unknown,
     * so they become "uncertain" and keep their slot until their window expires
     * (a window never blocks sending beyond its own hour).
     */
    public function recoverStaleReservations(): int
    {
        $count = EmailLog::query()
            ->where('status', EmailLog::STATUS_RESERVED)
            ->where('created_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update(['status' => EmailLog::STATUS_UNCERTAIN, 'error' => 'Interrupted: process ended before the SMTP result was recorded.', 'updated_at' => now()]);

        if ($count > 0) {
            Log::warning('email.reservations_recovered', ['count' => $count]);
        }

        return $count;
    }

    private function errorText(Throwable $error): string
    {
        return mb_substr($error::class.': '.$error->getMessage(), 0, 2000);
    }
}
