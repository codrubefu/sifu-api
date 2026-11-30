<?php

namespace App\Users\Services;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-account cap on FAILED logins, independent of the client IP (SEC-003).
 *
 * Only failures count, so an attacker cannot lock an account out of login by
 * sending unrelated requests (password reset, successful logins). A successful
 * login clears the counter. The key uses the validated organization ID and a
 * normalized e-mail, so alternative spellings ("+1", " 1") share one bucket (SEC-008).
 */
class LoginAttemptLimiter
{
    private const DECAY_SECONDS = 3600;

    public function tooManyFailures(int $organizationId, string $email): bool
    {
        return RateLimiter::tooManyAttempts($this->key($organizationId, $email), $this->maxFailures());
    }

    public function availableIn(int $organizationId, string $email): int
    {
        return RateLimiter::availableIn($this->key($organizationId, $email));
    }

    public function recordFailure(int $organizationId, string $email): void
    {
        RateLimiter::hit($this->key($organizationId, $email), self::DECAY_SECONDS);
    }

    public function clear(int $organizationId, string $email): void
    {
        RateLimiter::clear($this->key($organizationId, $email));
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function key(int $organizationId, string $email): string
    {
        return 'login-failures|'.hash('sha256', $organizationId.'|'.self::normalizeEmail($email));
    }

    private function maxFailures(): int
    {
        return max(1, (int) config('security.rate_limits.login_per_account_per_hour'));
    }
}
