<?php

use App\Http\Controllers\Operations\ReadinessController;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureTenantDomainIsEligible;
use App\Http\Middleware\EnsureTenantUser;
use App\Http\Middleware\RequireStaffPasswordChange;
use App\Http\Middleware\RequireTermsAcceptance;
use App\Http\Middleware\RequireTenantFeature;
use App\Http\Middleware\TrustConfiguredHosts;
use App\Http\Middleware\TrustConfiguredProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/ready', ReadinessController::class)
                ->name('operations.ready');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // These classes defer config access until request handling. The
        // Application builder has not bound the config repository yet.
        $middleware->trustHosts();
        $middleware->replace(
            TrustProxies::class,
            TrustConfiguredProxies::class,
        );
        $middleware->replace(
            TrustHosts::class,
            TrustConfiguredHosts::class,
        );

        $middleware->alias([
            'role' => CheckRole::class,
            'tenant.available' => EnsureTenantDomainIsEligible::class,
            'tenant.user' => EnsureTenantUser::class,
            'staff.password.current' => RequireStaffPasswordChange::class,
            'terms.accepted' => RequireTermsAcceptance::class,
            'tenant.feature' => RequireTenantFeature::class,
        ]);

        $middleware->redirectGuestsTo(fn (Request $request) => in_array($request->getHost(), config('tenancy.central_domains', []), true)
                ? route('admin.login')
                : route('login')
        );
        $middleware->redirectUsersTo(function (Request $request): string {
            if (in_array($request->getHost(), config('tenancy.central_domains', []), true)) {
                $admin = $request->user('central');

                return $admin?->role === 'super_admin' && $admin->is_active
                    ? route('admin.dashboard')
                    : route('landing');
            }

            return url('/dashboard');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['admin_password', 'code', 'token']);
    })->create();
