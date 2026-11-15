<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Http\Controllers\Controller;
use App\Support\Legal\PolicyDocument;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TermsAcceptanceController extends Controller
{
    public function __construct(
        private readonly PolicyDocument $policies,
        private readonly BuildOfflineOwnerKeyAction $offlineOwnerKey,
    ) {}

    public function create(Request $request): View|RedirectResponse
    {
        if ($this->guard($request) === 'central' || ! $this->isRequired()) {
            return redirect()->route($this->dashboardRoute($request));
        }

        $terms = $this->policies->load('terms');
        $user = $request->user($this->guard($request));
        if ($user->terms_accepted_at !== null && $user->terms_accepted_version === $terms['version']) {
            return redirect()->route($this->dashboardRoute($request));
        }

        $tenantContext = $this->guard($request) === 'web';

        return view('auth.login', [
            'renewal' => true,
            'termsRequired' => true,
            'terms' => $terms,
            'privacy' => $this->policies->load('privacy'),
            'tenantContext' => $tenantContext,
            'offlineDeviceOwnerKey' => $tenantContext
                ? $this->offlineOwnerKey->execute(tenant(), $request->user('web'))
                : null,
            'acceptRoute' => $tenantContext ? 'tenant.legal.accept' : 'legal.accept',
            'acceptStoreRoute' => $tenantContext ? 'tenant.legal.accept.store' : 'legal.accept.store',
            'logoutRoute' => $tenantContext ? 'logout' : 'admin.logout',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->guard($request) === 'web' && $this->isRequired(), 409, 'Terms acceptance is required only for tenant accounts.');

        $version = $this->policies->load('terms')['version'];
        $request->validate([
            'terms_accepted' => ['required', 'accepted'],
            'terms_version' => ['required', 'string', Rule::in([$version])],
        ]);

        $user = $request->user($this->guard($request));
        if ($user->terms_accepted_at === null || $user->terms_accepted_version !== $version) {
            $user->terms_accepted_version = $version;
            $user->terms_accepted_at = now();
            $user->save();
        }

        return redirect()->route($this->dashboardRoute($request));
    }

    private function isRequired(): bool
    {
        return (bool) config('legal.require_terms_acceptance') && $this->policies->bothReady();
    }

    private function guard(Request $request): string
    {
        return in_array($request->getHost(), config('tenancy.central_domains', []), true)
            ? 'central'
            : 'web';
    }

    private function dashboardRoute(Request $request): string
    {
        return $this->guard($request) === 'central' ? 'admin.dashboard' : 'app.dashboard';
    }
}
