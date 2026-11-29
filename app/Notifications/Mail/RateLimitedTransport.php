<?php

namespace App\Notifications\Mail;

use App\Notifications\Services\EmailRateLimiter;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Decorates every mailer transport: the single point where an e-mail leaves the
 * application. Enforces the global hourly limit, skips already-sent duplicates and
 * writes the email_logs row, whatever flow (queued, sync, any mailer) produced it.
 */
class RateLimitedTransport implements TransportInterface
{
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly EmailRateLimiter $limiter,
        private readonly string $mailerName,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $meta = $this->meta($message, $envelope);

        if ($this->limiter->alreadySent($meta['idempotency_key'])) {
            $this->limiter->recordDuplicate($meta);

            return null;
        }

        // Throws EmailRateLimitExceeded before any SMTP traffic when the window is full.
        $log = $this->limiter->reserve($meta);

        try {
            $sent = $this->inner->send($message, $envelope);
        } catch (Throwable $error) {
            self::definitelyNotDelivered($error)
                ? $this->limiter->release($log, $error)
                : $this->limiter->markUncertain($log, $error);

            throw $error;
        }

        $this->limiter->confirm($log, $sent?->getMessageId());

        return $sent;
    }

    /**
     * True only when the server cannot have accepted the message: it answered with
     * an error code, or the connection/authentication never succeeded. A broken
     * connection after DATA is ambiguous (SMTP is not exactly-once) and keeps its slot.
     */
    public static function definitelyNotDelivered(Throwable $error): bool
    {
        if ($error instanceof UnexpectedResponseException) {
            return true;
        }

        $message = $error->getMessage();

        return str_starts_with($message, 'Connection could not be established')
            || str_starts_with($message, 'Failed to authenticate')
            || str_contains($message, 'Unable to connect');
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }

    public function inner(): TransportInterface
    {
        return $this->inner;
    }

    /** Transparent for transport-specific API, e.g. ArrayTransport::messages() in tests. */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }

    private function meta(RawMessage $message, ?Envelope $envelope): array
    {
        $context = $message instanceof Message
            ? EmailContext::extract($message)
            : ['organization_id' => null, 'user_id' => null, 'type' => null, 'idempotency_key' => null];

        if ($context['organization_id'] === null && preg_match('/^organization_(\d+)$/', $this->mailerName, $match)) {
            $context['organization_id'] = (int) $match[1];
        }

        try {
            $recipients = ($envelope ?? Envelope::create($message))->getRecipients();
        } catch (Throwable) {
            $recipients = [];
        }

        return $context + [
            'mailer' => $this->mailerName,
            'subject' => $message instanceof Email ? $message->getSubject() : null,
            'recipients' => implode(', ', array_map(fn (Address $address) => $address->getAddress(), $recipients)) ?: null,
        ];
    }
}
