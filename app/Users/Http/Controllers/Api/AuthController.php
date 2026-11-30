<?php

namespace App\Users\Http\Controllers\Api;

use App\Users\Http\Controllers\Controller;
use App\Users\Models\PersonalAccessToken;
use App\Users\Models\User;
use App\Users\Services\BearerTokenService;
use App\Users\Services\LoginAttemptLimiter;
use App\Users\Services\OrganizationAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function __construct(
        private readonly BearerTokenService $tokens,
        private readonly OrganizationAccessService $organizationAccess,
        private readonly LoginAttemptLimiter $loginAttempts,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'password' => ['required', 'string'],
        ]);

        $organizationId = (int) $credentials['organization_id'];

        if ($this->loginAttempts->tooManyFailures($organizationId, $credentials['email'])) {
            $retryAfter = $this->loginAttempts->availableIn($organizationId, $credentials['email']);

            return response()->json([
                'message' => 'Too many failed login attempts. Please try again later.',
            ], 429, ['Retry-After' => $retryAfter]);
        }

        $user = User::query()
            ->where('email', $credentials['email'])
            ->where('organization_id', $organizationId)
            ->first();

        // Always run one hash check, so response time does not reveal whether the account exists.
        $passwordMatches = Hash::check($credentials['password'], $user?->password ?? $this->dummyPasswordHash());

        if (! $user || ! $user->active || $user->password === null || ! $passwordMatches) {
            $this->loginAttempts->recordFailure($organizationId, $credentials['email']);
            $this->logAuthentication($request, false, $user?->id, $organizationId, $credentials['email']);

            return response()->json([
                'message' => 'Invalid credentials.',
            ], 401);
        }

        $this->loginAttempts->clear($organizationId, $credentials['email']);
        $this->logAuthentication($request, true, $user->id, $user->organization_id, $credentials['email']);

        return response()->json([
            'token' => $this->tokens->create($user),
            'token_type' => 'Bearer',
            'user' => $this->organizationAccess->loadUserAccessRelations($user),
        ]);
    }

    private function logAuthentication(Request $request, bool $successful, ?int $userId, int $organizationId, string $declaredIdentity): void
    {
        Log::info('API authentication attempt', [
            'successful' => $successful,
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'declared_identity_hash' => hash('sha256', mb_strtolower($declaredIdentity)),
            'ip' => $request->ip(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $this->organizationAccess->loadUserAccessRelations($request->user()),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $accessToken = $request->attributes->get('access_token');

        if ($accessToken instanceof PersonalAccessToken) {
            $this->tokens->revoke($accessToken);
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    private function dummyPasswordHash(): string
    {
        return Cache::rememberForever('auth.dummy_password_hash', fn (): string => Hash::make(Str::random(40)));
    }
}
