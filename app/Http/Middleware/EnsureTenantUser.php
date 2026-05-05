<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        if (auth()->user()->role === 'super_admin') {
            abort(403, 'Super admins cannot access tenant areas.');
        }

        if (!auth()->user()->tenant_id) {
            abort(403, 'No tenant assigned to this user.');
        }

        return $next($request);
    }
}
