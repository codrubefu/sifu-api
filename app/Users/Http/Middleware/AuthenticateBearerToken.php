<?php

namespace App\Users\Http\Middleware;

use App\Users\Services\BearerTokenService;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Implements AuthenticatesRequests so the framework's middleware priority list runs it
 * before SubstituteBindings. Implicit route-model binding must see the authenticated
 * user, otherwise the organization global scope is inactive while the model is resolved
 * (SEC-001: cross-tenant access through route-model binding).
 */
class AuthenticateBearerToken implements AuthenticatesRequests
{
    public function __construct(private readonly BearerTokenService $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();

        if (! $plainTextToken) {
            return $this->unauthenticated();
        }

        $accessToken = $this->tokens->findValidToken($plainTextToken);

        if (! $accessToken || ! $accessToken->user->active) {
            return $this->unauthenticated();
        }

        $request->attributes->set('access_token', $accessToken);
        $request->setUserResolver(fn () => $accessToken->user);
        Auth::setUser($accessToken->user);

        return $next($request);
    }

    private function unauthenticated(): JsonResponse
    {
        return response()->json([
            'message' => 'Unauthenticated.',
        ], 401);
    }
}
