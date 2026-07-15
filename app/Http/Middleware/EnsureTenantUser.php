<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! tenancy()->initialized) {
            abort(404);
        }

        if (tenant('status') !== 'active') {
            abort(403, 'This tenant workspace is inactive.');
        }

        if (! auth('web')->check()) {
            return redirect()->route('login');
        }

        $boundTenantId = $request->session()->get('tenant_context_id');
        if (! is_string($boundTenantId) || ! hash_equals((string) tenant('id'), $boundTenantId)) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403, 'Your session is not valid for this workspace.');
        }

        if (auth('web')->user()->role === 'super_admin') {
            abort(403, 'Super admins cannot access tenant areas.');
        }

        if (! auth('web')->user()->is_active) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403, 'This user account is inactive.');
        }

        return $next($request);
    }
}
