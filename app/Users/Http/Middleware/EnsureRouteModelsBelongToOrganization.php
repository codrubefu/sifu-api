<?php

namespace App\Users\Http\Middleware;

use App\Users\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defence in depth for SEC-001: after route-model binding, every bound Eloquent model
 * that carries an organization_id must belong to the authenticated user's organization.
 * Shared rows (NULL organization_id) stay readable, matching the organization global
 * scope; writes to them remain blocked by BelongsToAuthenticatedOrganization.
 *
 * The middleware is a no-op for unauthenticated requests and for users without an
 * organization (the same cases in which the global scope is inactive). A foreign
 * record yields 404 so its existence is not disclosed.
 */
class EnsureRouteModelsBelongToOrganization
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = $request->route();

        if (! $user instanceof User || $user->organization_id === null || ! is_object($route)) {
            return $next($request);
        }

        foreach ($route->parameters() as $parameter) {
            if ($parameter instanceof Model && $this->belongsToAnotherOrganization($parameter, (int) $user->organization_id)) {
                abort(404);
            }
        }

        return $next($request);
    }

    private function belongsToAnotherOrganization(Model $model, int $organizationId): bool
    {
        if (! array_key_exists('organization_id', $model->getAttributes())) {
            return false;
        }

        $owner = $model->getAttribute('organization_id');

        return $owner !== null && (int) $owner !== $organizationId;
    }
}
