<?php

namespace App\Notifications\Services;

use App\Notifications\Mail\EmailContext;
use App\Notifications\Mail\EmailFormatter;
use App\Notifications\Models\NotificationDelivery;
use App\Notifications\Models\PushDevice;
use App\Payments\Models\Payment;
use App\Payments\Services\ReceiptService;
use App\Sms\Services\SmsPortalService;
use App\Users\Models\User;
use App\Users\Services\OrganizationMailerService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class NotificationSender
{
    public function __construct(
        private readonly OrganizationMailerService $organizationMailer,
        private readonly EmailTemplateService $emailTemplates,
        private readonly ReceiptService $receipts,
    ) {}

    /** @return array{provider:string,external_id:?string} */
    public function send(NotificationDelivery $delivery): array
    {
        $user = $delivery->user;
        $message = $this->render($delivery);

        return match ($delivery->channel) {
            'sms' => $this->sms($user->phone, $message),
            'mail' => $this->mail($user, $message, $delivery),
            'push' => $this->push($user, $message),
            default => throw new RuntimeException("Unsupported notification channel: {$delivery->channel}"),
        };
    }

    private function render(NotificationDelivery $delivery): string
    {
        // Template keys contain dots (e.g. occurrence.cancelled), so they cannot be read with config() dot notation.
        $template = (string) (config('notifications.templates', [])[$delivery->template] ?? $delivery->template);
        foreach (EmailFormatter::formatValues((array) $delivery->payload) as $key => $value) {
            $template = str_replace(':'.$key, (string) $value, $template);
        }

        return trim($template);
    }

    private function sms(?string $to, string $message): array
    {
        if (! $to || ! app(SmsPortalService::class)->send($to, $message)) {
            throw new RuntimeException('SMS provider rejected the message.');
        }

        return ['provider' => 'smsportal', 'external_id' => null];
    }

    private function mail(User $user, string $message, NotificationDelivery $delivery): array
    {
        if (! $user->email) {
            throw new RuntimeException('User has no e-mail address.');
        }

        $mailerName = $user->organization ? $this->organizationMailer->mailerNameFor($user->organization) : null;
        $fromAddress = $mailerName ? $user->organization->smtpSetting?->from_address : null;
        $fromName = $mailerName ? $user->organization->smtpSetting?->from_name : null;

        $subject = (string) config('notifications.subject');
        if (isset(EmailTemplateService::DEFAULTS[$delivery->template])) {
            $content = $this->emailTemplates->render($user, $delivery->template, $delivery->payload);
            $subject = $content['subject'];
            $message = $content['body'];
        }
        $payment = null;
        if ($delivery->template === 'payment.confirmed') {
            $payment = Payment::withoutGlobalScopes()->where('organization_id', $user->organization_id)->whereNotNull('receipt_number')->findOrFail($delivery->payload['payment_id']);
        }

        $view = ['body' => $message, 'organization' => $user->organization, 'preheader' => $subject];
        Mail::mailer($mailerName ?? config('mail.default'))->send(['html' => 'emails.template', 'text' => 'emails.template-text'], $view, function ($mail) use ($user, $fromAddress, $fromName, $subject, $payment, $delivery): void {
            $mail->to($user->email)->subject($subject);
            EmailContext::tag($mail->getSymfonyMessage(), $user->organization_id, $user->id, $delivery->template, 'notification-delivery:'.$delivery->id);
            if ($payment) {
                $mail->attachData($this->receipts->pdf($payment), $this->receipts->filename($payment), ['mime' => 'application/pdf']);
            }
            if ($fromAddress) {
                $mail->from($fromAddress, $fromName);
            }
        });

        return ['provider' => $mailerName ?? (string) config('mail.default'), 'external_id' => null];
    }

    private function push(User $user, string $message): array
    {
        $devices = $user->pushDevices()->get();
        // Transitional compatibility: old tokens remain deliverable until clients register devices.
        if ($devices->isEmpty() && filled($user->push_token)) {
            $devices->push(new PushDevice(['token' => $user->push_token]));
        }
        if ($devices->isEmpty()) {
            throw new RuntimeException('User has no push token.');
        }
        $ids = [];
        foreach ($devices as $device) {
            $response = Http::withToken((string) config('services.push.token'))->post((string) config('services.push.endpoint'), ['token' => $device->token, 'message' => $message]);
            if (in_array($response->status(), [404, 410], true)) {
                if ($device->exists) {
                    $device->delete();
                }

                continue;
            }
            if ($response->failed()) {
                throw new RuntimeException('Push provider rejected the message.');
            }
            if ($device->exists) {
                $device->update(['last_used_at' => now()]);
            }
            if ($response->json('id')) {
                $ids[] = $response->json('id');
            }
        }

        return ['provider' => 'push', 'external_id' => $ids === [] ? null : implode(',', $ids)];
    }
}
