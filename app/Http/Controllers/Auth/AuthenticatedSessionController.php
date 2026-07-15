<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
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

        return redirect()->to('/dashboard');
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $redirectTo = route('landing');

        Auth::guard($this->guardName($request))->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->to($redirectTo);
    }

    private function guardName(Request $request): string
    {
        return in_array($request->getHost(), config('tenancy.central_domains', []), true)
            ? 'central'
            : 'web';
    }
}
