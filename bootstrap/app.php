<?php

use App\Events\Http\Middleware\EnforceInstructorScope;
use App\Users\Http\Middleware\AuthenticateBearerToken;
use App\Users\Http\Middleware\EnforceOrganizationLimits;
use App\Users\Http\Middleware\EnsureRouteModelsBelongToOrganization;
use App\Users\Http\Middleware\RequireModule;
use App\Users\Http\Middleware\RequireRight;
use App\Users\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // Runs after SubstituteBindings; AuthenticateBearerToken implements AuthenticatesRequests,
        // so the priority list authenticates before binding (SEC-001) and this check sees the user.
        $middleware->appendToGroup('api', EnsureRouteModelsBelongToOrganization::class);
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies);
        }
        $middleware->alias([
            'auth.bearer' => AuthenticateBearerToken::class,
            'right' => RequireRight::class,
            'module' => RequireModule::class,
            'organization.limits' => EnforceOrganizationLimits::class,
            'instructor.scope' => EnforceInstructorScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
