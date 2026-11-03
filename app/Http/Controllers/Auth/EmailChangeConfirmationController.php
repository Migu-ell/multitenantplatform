<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

final class EmailChangeConfirmationController extends Controller
{
    public function show(Tenant $tenant, string $requestid): Response
    {
        return $this->page('confirm', $tenant, $requestid);
    }

    public function confirm(Request $request, Tenant $tenant, string $requestid, UpdateAdministratorEmail $update): Response
    {
        try {
            $token = $request->input('token');
            if (! is_string($token)) {
                return $this->page('invalid', $tenant, $requestid);
            }
            $email = $update->confirm($tenant, $requestid, $token);

            return $this->page('success', $tenant, $requestid, $email);
        } catch (Throwable) {
            return $this->page('invalid', $tenant, $requestid);
        }
    }

    private function page(string $state, Tenant $tenant, string $requestid, ?string $newEmail = null): Response
    {
        $domain = $tenant->domains()->value('domain');
        $loginUrl = is_string($domain) ? 'https://'.$domain.'/login' : '/';

        return response()->view('auth.confirm-email-change', [
            'state' => $state, 'shopName' => null, 'newEmail' => $newEmail,
            'confirmAction' => route('email-change.confirm.submit', ['tenant' => $tenant, 'requestid' => $requestid]),
            'loginUrl' => $loginUrl,
        ])->withHeaders(['Cache-Control' => 'no-store, private, max-age=0', 'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow', 'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'"]);
    }
}
