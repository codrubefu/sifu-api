<?php

namespace App\Payments\Services;

use App\Payments\Models\Payment;
use App\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Copies onto a payment the data it must keep after the client, the payable
 * (service assignment / event booking) or the recording admin is deleted.
 */
class PaymentSnapshotService
{
    /**
     * @return array{client_user_id: ?int, client_first_name: ?string, client_last_name: ?string, client_email: ?string, payable_description: ?string, invoice_number: ?string, bill_number: ?string}
     */
    public function attributesFor(string $modelType, ?int $modelId): array
    {
        $attributes = [
            'client_user_id' => null, 'client_first_name' => null, 'client_last_name' => null, 'client_email' => null,
            'payable_description' => null, 'invoice_number' => null, 'bill_number' => null,
        ];

        if (! $modelId) {
            return $attributes;
        }

        if ($modelType === Payment::MODEL_TYPE_SERVICE_USER) {
            $row = DB::table('service_user')
                ->join('services', 'services.id', '=', 'service_user.service_id')
                ->leftJoin('users', 'users.id', '=', 'service_user.user_id')
                ->where('service_user.id', $modelId)
                ->first([
                    'service_user.user_id', 'service_user.invoice_number', 'service_user.bill_number',
                    'service_user.start_date', 'service_user.expires_at', 'services.id as service_id', 'services.name as service_name',
                    'users.first_name', 'users.last_name', 'users.email',
                ]);

            if (! $row) {
                return $attributes;
            }

            $parts = ['serviciu '.$row->service_name.' #'.$row->service_id];
            if ($row->start_date) {
                $parts[] = 'start '.$this->formatDate($row->start_date);
            }
            if ($row->expires_at) {
                $parts[] = 'expira '.$this->formatDate($row->expires_at);
            }

            return array_merge($attributes, $this->clientAttributes($row), [
                'payable_description' => implode(' | ', $parts),
                'invoice_number' => $row->invoice_number,
                'bill_number' => $row->bill_number,
            ]);
        }

        if ($modelType === Payment::MODEL_TYPE_EVENT_OCCURRENCE_USER) {
            $row = DB::table('event_occurrence_user')
                ->join('event_occurrences', 'event_occurrences.id', '=', 'event_occurrence_user.event_occurrence_id')
                ->join('events', 'events.id', '=', 'event_occurrences.event_id')
                ->leftJoin('users', 'users.id', '=', 'event_occurrence_user.user_id')
                ->where('event_occurrence_user.id', $modelId)
                ->first([
                    'event_occurrence_user.user_id', 'event_occurrence_user.invoice_number',
                    'events.title', 'event_occurrences.start_datetime',
                    'users.first_name', 'users.last_name', 'users.email',
                ]);

            if (! $row) {
                return $attributes;
            }

            $parts = ['eveniment '.$row->title];
            if ($row->start_datetime) {
                $parts[] = 'data '.$this->formatDate($row->start_datetime);
            }

            return array_merge($attributes, $this->clientAttributes($row), [
                'payable_description' => implode(' | ', $parts),
                'invoice_number' => $row->invoice_number,
            ]);
        }

        return $attributes;
    }

    public function userName(?int $userId): ?string
    {
        if (! $userId) {
            return null;
        }

        $user = DB::table('users')->where('id', $userId)->first(['first_name', 'last_name', 'email']);
        if (! $user) {
            return null;
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->email;
    }

    /**
     * Re-reads the live payable and keeps the previous snapshot for anything that no longer exists.
     */
    public function refresh(Payment $payment): void
    {
        $attributes = $this->attributesFor((string) $payment->model_type, $payment->model_id);
        $attributes['admin_name'] = $this->userName($payment->admin_id);

        $payment->forceFill(array_filter($attributes, fn ($value): bool => $value !== null))->saveQuietly();
    }

    /**
     * Refreshes every payment that belongs to (or was recorded by) the user, right before the user is deleted.
     */
    public function refreshForUser(User $user): void
    {
        $serviceUserIds = DB::table('service_user')->where('user_id', $user->id)->pluck('id');
        $eventUserIds = DB::table('event_occurrence_user')->where('user_id', $user->id)->pluck('id');

        Payment::query()
            ->where(function ($query) use ($user, $serviceUserIds, $eventUserIds): void {
                $query->where('client_user_id', $user->id)
                    ->orWhere('admin_id', $user->id)
                    ->orWhere(fn ($query) => $query->where('model_type', Payment::MODEL_TYPE_SERVICE_USER)->whereIn('model_id', $serviceUserIds))
                    ->orWhere(fn ($query) => $query->where('model_type', Payment::MODEL_TYPE_EVENT_OCCURRENCE_USER)->whereIn('model_id', $eventUserIds));
            })
            ->orderBy('id')
            ->each(fn (Payment $payment) => $this->refresh($payment));
    }

    private function clientAttributes(object $row): array
    {
        // Users anonymized by the former erasure flow carry no real identity worth copying.
        if (is_string($row->email) && str_ends_with($row->email, '@invalid.local')) {
            return ['client_user_id' => $row->user_id ? (int) $row->user_id : null];
        }

        return [
            'client_user_id' => $row->user_id ? (int) $row->user_id : null,
            'client_first_name' => $row->first_name,
            'client_last_name' => $row->last_name,
            'client_email' => $row->email,
        ];
    }

    private function formatDate(Carbon|string $date): string
    {
        return Carbon::parse($date)->format('d-M-Y');
    }
}
