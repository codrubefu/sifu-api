<?php

namespace App\Users\Support;

use Closure;

/**
 * Blocks SSRF through organization SMTP settings: the host must not be (or
 * resolve to) a loopback, private, link-local or otherwise reserved address.
 *
 * Checked when settings are saved and again right before a transport is
 * built, which narrows the window for DNS rebinding.
 */
class SmtpHostGuard
{
    public const ALLOWED_PORTS = [25, 465, 587, 2525];

    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    /**
     * Override DNS resolution (tests).
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function isAllowed(?string $host): bool
    {
        if (filter_var(config('security.smtp.allow_private_hosts'), FILTER_VALIDATE_BOOL)) {
            return true;
        }

        $host = mb_strtolower(trim((string) $host, " \t\n\r\0\x0B[]."));

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host);
        }

        foreach (self::resolve($host) as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    private static function isPublicIp(string $ip): bool
    {
        if (str_starts_with(mb_strtolower($ip), '::ffff:')) {
            $ip = substr($ip, 7);
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        if (self::$resolver) {
            return (self::$resolver)($host);
        }

        $ips = @gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];

        foreach ($records as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
