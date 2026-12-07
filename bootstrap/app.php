<?php

use App\Http\Middleware\BlockWritesForReadOnlyUsers;
use App\Http\Middleware\ConsentRequiredMiddleware;
use App\Http\Middleware\CorrelationIdMiddleware;
use App\Http\Middleware\EnforceTokenAbility;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\OrganizationContextMiddleware;
use App\Http\Middleware\RefuseLocalSignIn;
use App\Http\Middleware\ResetTenantContext;
use App\Http\Middleware\ReverifyWithInfoDot;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Services\Guardian\ErrorCounter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Listeners are registered by hand in the event providers. Discovery on top ran each of them twice.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        // Correlation ID on every request — must be first for log context
        $middleware->prepend(CorrelationIdMiddleware::class);

        // Tenant context comes before route model binding, and starts empty on every request.
        $middleware->prepend(ResetTenantContext::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, OrganizationContextMiddleware::class);
        // R-81: where a route carries both, the person's companies follow InfoDot before the open business is decided
        // (off unless DOTCONNECT_ENABLED). Without this the priority list would run `org.context` first.
        $middleware->prependToPriorityList(OrganizationContextMiddleware::class, FollowBusinessContext::class);

        // Security headers on every response
        $middleware->append(SecurityHeadersMiddleware::class);

        // CORS handling for API routes
        $middleware->api(prepend: [HandleCors::class]);

        // Webhooks carry a provider signature, verified in their controllers, and cannot send a CSRF token.
        $middleware->preventRequestForgery(except: ['webhooks/stripe', 'social/webhooks/*']);

        // Custom aliases
        $middleware->alias([
            'org.context' => OrganizationContextMiddleware::class,
            'token.ability' => EnforceTokenAbility::class,
            'reverify' => ReverifyWithInfoDot::class,
            'local.signin' => RefuseLocalSignIn::class,
            'consent.required' => ConsentRequiredMiddleware::class,
            'entitled' => EnsureCompanyEntitled::class,
            'writable' => BlockWritesForReadOnlyUsers::class,
            // R-81: only ever beside `org.context` and `entitled` on the signed-in group, never in the web group.
            'follows' => FollowBusinessContext::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Feeds the guardian's hourly error counter (ErrorRateCheck). The
        // counter swallows its own failures, so this cannot break reporting.
        $exceptions->report(function (Throwable $e): void {
            app(ErrorCounter::class)->record($e);
        });
    })->create();
