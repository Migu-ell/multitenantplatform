<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Support\Auth\TenantSessionFingerprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $guard = $request->guardName();
        $user = Auth::guard($guard)->user();

        if ($guard === 'central') {
            return redirect()->route('admin.dashboard');
        }

        $request->session()->put('tenant_context_id', (string) tenant('id'));
        $request->session()->put(TenantSessionFingerprint::SESSION_KEY, TenantSessionFingerprint::for($user));

        if (in_array($user->role, ['cashier', 'technician'], true) && $user->password_change_required) {
            return redirect()->route('staff.password.change');
        }

        return redirect()->to('/dashboard');
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): JsonResponse|RedirectResponse
    {
        $guard = $this->guardName($request);
        $redirectTo = $guard === 'web' ? route('login') : route('landing');

        Auth::guard($guard)->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        if ($guard === 'web' && (
            $request->expectsJson()
            || $request->header('X-MAGJP-PWA-Logout') === '1'
        )) {
            return response()
                ->json(['redirect_to' => $redirectTo])
                ->header('Cache-Control', 'no-store')
                ->header('Clear-Site-Data', '"cache"');
        }

        $response = redirect()->to($redirectTo);

        if ($guard === 'web') {
            $response->headers->set('Clear-Site-Data', '"cache", "storage"');
        }

        return $response;
    }

    private function guardName(Request $request): string
    {
        return in_array($request->getHost(), config('tenancy.central_domains', []), true)
            ? 'central'
            : 'web';
    }
}
