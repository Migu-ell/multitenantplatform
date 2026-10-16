<?php

namespace App\Http\Middleware;

use App\Support\Auth\TenantSessionFingerprint;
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

        $user = auth('web')->user();
        $boundTenantId = $request->session()->get('tenant_context_id');
        if ($boundTenantId === null && auth('web')->viaRemember()
            && $user->belongsToCurrentTenant()
            && $user->is_active
            && $user->role !== 'super_admin') {
            $request->session()->put('tenant_context_id', (string) tenant('id'));
            $boundTenantId = (string) tenant('id');
        }
        if (! is_string($boundTenantId) || ! hash_equals((string) tenant('id'), $boundTenantId)) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403, 'Your session is not valid for this workspace.');
        }

        $user = auth('web')->user();
        if (! $user->belongsToCurrentTenant()) {
            abort(403, 'This account is not in the current workspace.');
        }
        $user = $user->fresh();
        if ($user === null) {
            auth('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }
        auth('web')->setUser($user);

        if ($user->role === 'super_admin') {
            abort(403, 'Super admins cannot access tenant areas.');
        }

        if (! $user->is_active) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403, 'This user account is inactive.');
        }

        $fingerprint = $request->session()->get(TenantSessionFingerprint::SESSION_KEY);
        if ($fingerprint === null && auth('web')->viaRemember()) {
            $fingerprint = TenantSessionFingerprint::for(auth('web')->user());
            $request->session()->put(TenantSessionFingerprint::SESSION_KEY, $fingerprint);
        }
        if (! auth('web')->user()->belongsToCurrentTenant() || ! is_string($fingerprint) || ! hash_equals(TenantSessionFingerprint::for(auth('web')->user()), $fingerprint)) {
            auth('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Sign in again to continue. Your password or session changed.'], 401);
            }

            return redirect()->route('login')->with('status', 'Sign in again to continue. Your password or session changed.');
        }

        return $next($request);
    }
}
