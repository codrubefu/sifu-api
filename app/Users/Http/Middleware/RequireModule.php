<?php

namespace App\Users\Http\Middleware;

use App\Users\Services\OrganizationAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks a route when its module is disabled for the caller's organization
 * (organization_disabled_modules or the config fallback). Covers routes that are
 * not protected by a right, such as the member's own /me/* endpoints.
 */
class RequireModule
{
    public function __construct(private readonly OrganizationAccessService $organizationAccess) {}

    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        foreach ($modules as $module) {
            if ($this->organizationAccess->isModuleDisabled($module, $user->organization_id)) {
                return response()->json(['message' => 'Module disabled.', 'module' => $module], 403);
            }
        }

        return $next($request);
    }
}
