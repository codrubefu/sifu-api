<?php

namespace App\Notifications\Jobs;

use App\Notifications\Jobs\Middleware\DeferWhenEmailRateLimited;
use App\Notifications\Mail\EmailRateLimitExceeded;
use App\Notifications\Models\NotificationDelivery;
use App\Notifications\Services\EmailRateLimiter;
use App\Notifications\Services\NotificationSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendNotificationDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;
    public array $backoff = [60, 300, 900];

    public function __construct(public int $deliveryId) {}

    /** Mail deliveries wait for the next window instead of failing when the hourly limit is reached. */
    public function middleware(): array
    {
        return [new DeferWhenEmailRateLimited(precheck: false)];
    }

    public function handle(NotificationSender $sender, ?EmailRateLimiter $emailLimiter = null): void
    {
        $emailLimiter ??= app(EmailRateLimiter::class);
        $delivery = NotificationDelivery::query()->with('user')->findOrFail($this->deliveryId);
        if (in_array($delivery->status, ['sent', 'skipped'], true)) return;

        $scope = $delivery->consent_scope ?: 'all';
        if (! $delivery->user->consentsToScope($delivery->channel, $scope)) {
            $delivery->update(['status' => 'skipped', 'skip_reason' => 'consent']);
            return;
        }

        // Cheap check before rendering/attachments; the transport re-checks atomically.
        if ($delivery->channel === 'mail' && ! $emailLimiter->hasCapacity()) {
            throw new EmailRateLimitExceeded($emailLimiter->nextWindowStart(), $emailLimiter->limit());
        }

        $attemptNumber = $delivery->attempts()->count() + 1;
        $attempt = $delivery->attempts()->create([
            'template' => $delivery->template,
            'channel' => $delivery->channel,
            'provider' => $this->provider($delivery->channel),
            'status' => 'processing',
            'attempt' => $attemptNumber,
        ]);

        try {
            $result = $sender->send($delivery);
            $attempt->update(['provider' => $result['provider'], 'external_id' => $result['external_id'], 'status' => 'sent']);
            $delivery->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (EmailRateLimitExceeded $exception) {
            // Not an attempt: nothing reached SMTP. The delivery keeps its status and is deferred.
            $attempt->delete();
            throw $exception;
        } catch (Throwable $exception) {
            $attempt->update(['status' => 'failed', 'error' => $exception->getMessage()]);
            $delivery->update(['status' => 'failed']);
            throw $exception;
        }
    }

    private function provider(string $channel): string
    {
        return match ($channel) { 'sms' => 'smsportal', 'mail' => (string) config('mail.default'), 'push' => 'push', default => 'unknown' };
    }
}
