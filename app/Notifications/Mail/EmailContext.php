<?php

namespace App\Notifications\Mail;

use Symfony\Component\Mime\Message;

/**
 * Internal metadata travelling with an outgoing message as X-Sifu-* headers so the
 * transport can log who sent what. RateLimitedTransport strips these headers before
 * the message leaves the application.
 */
final class EmailContext
{
    public const ORGANIZATION = 'X-Sifu-Organization-Id';

    public const USER = 'X-Sifu-User-Id';

    public const TYPE = 'X-Sifu-Mail-Type';

    public const IDEMPOTENCY_KEY = 'X-Sifu-Idempotency-Key';

    public static function tag(Message $message, ?int $organizationId, ?int $userId, ?string $type, ?string $idempotencyKey = null): void
    {
        $headers = $message->getHeaders();
        foreach ([self::ORGANIZATION => $organizationId, self::USER => $userId, self::TYPE => $type, self::IDEMPOTENCY_KEY => $idempotencyKey] as $name => $value) {
            $headers->remove($name);
            if ($value !== null && $value !== '') {
                $headers->addTextHeader($name, (string) $value);
            }
        }
    }

    /**
     * Read and remove the internal headers.
     *
     * @return array{organization_id:?int,user_id:?int,type:?string,idempotency_key:?string}
     */
    public static function extract(Message $message): array
    {
        $headers = $message->getHeaders();
        $read = function (string $name) use ($headers): ?string {
            $value = $headers->get($name)?->getBodyAsString();
            $headers->remove($name);

            return $value === null || $value === '' ? null : $value;
        };

        $organizationId = $read(self::ORGANIZATION);
        $userId = $read(self::USER);

        return [
            'organization_id' => $organizationId !== null ? (int) $organizationId : null,
            'user_id' => $userId !== null ? (int) $userId : null,
            'type' => $read(self::TYPE),
            'idempotency_key' => $read(self::IDEMPOTENCY_KEY),
        ];
    }
}
