<?php

namespace App\Users\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides Swagger UI / OpenAPI JSON unless explicitly enabled
 * (security.api_docs.enabled, off by default in production).
 */
class RestrictApiDocs
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(filter_var(config('security.api_docs.enabled'), FILTER_VALIDATE_BOOL), 404);

        return $next($request);
    }
}
