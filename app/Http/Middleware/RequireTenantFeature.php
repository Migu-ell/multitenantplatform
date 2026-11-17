<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireTenantFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        $allowed = match ($feature) {
            'repairs' => tenant()->allowsRepairs(),
            'analytics' => tenant()->allowsAnalytics(),
            default => false,
        };
        abort_unless($allowed, 403, 'This feature is not included in your current plan.');

        return $next($request);
    }
}
