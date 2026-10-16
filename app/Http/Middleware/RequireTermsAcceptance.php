<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Legal\PolicyDocument;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireTermsAcceptance
{
    public function __construct(private readonly PolicyDocument $policies) {}

    public function handle(Request $request, Closure $next, string $guard): Response
    {
        if ($guard !== 'web' || ! config('legal.require_terms_acceptance') || ! $this->policies->bothReady()) {
            return $next($request);
        }

        $user = $request->user($guard);
        if ($user === null) {
            abort(401);
        }

        $version = $this->policies->load('terms')['version'];
        if ($user->terms_accepted_at !== null && $user->terms_accepted_version === $version) {
            return $next($request);
        }

        // Refresh authentication and replay queued sales during policy renewal.
        // First-time users must still accept the policies before using the POS.
        if ($guard === 'web'
            && $request->routeIs('app.sales.offline-session', 'app.sales.offline-sync')
            && $user->terms_accepted_at !== null
            && is_string($user->terms_accepted_version)
            && trim($user->terms_accepted_version) !== ''
        ) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Terms acceptance is required before continuing.',
                'accept_url' => route($this->acceptRoute($guard)),
            ], 428);
        }

        return redirect()->route($this->acceptRoute($guard));
    }

    private function acceptRoute(string $guard): string
    {
        return $guard === 'central' ? 'legal.accept' : 'tenant.legal.accept';
    }
}
