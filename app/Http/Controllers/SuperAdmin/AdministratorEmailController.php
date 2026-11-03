<?php

declare(strict_types=1);

namespace App\Http\Controllers\SuperAdmin;

use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\SendAdministratorEmailCodeRequest;
use App\Http\Requests\SuperAdmin\UpdateAdministratorEmailRequest;
use App\Models\Tenant;
use App\Support\Auth\CentralAdministratorEmailChallenge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AdministratorEmailController extends Controller
{
    public function cancel(Request $request, Tenant $tenant, int $administrator, UpdateAdministratorEmail $update): RedirectResponse
    {
        $update->cancel($tenant, $administrator, $request->user('central'), 'central');

        return redirect()->to(route('admin.tenants.show', $tenant).'#administrator-email')->with('success', 'Pending email confirmation cancelled.');
    }

    public function sendCode(SendAdministratorEmailCodeRequest $request, Tenant $tenant, int $administrator, CentralAdministratorEmailChallenge $codes): RedirectResponse
    {
        try {
            $challenge = $codes->issue($request->user('central'), $tenant, $administrator, $request->validated());
        } catch (ValidationException $error) {
            return redirect()->to(route('admin.tenants.show', $tenant).'#administrator-email')
                ->withErrors($error->errors(), 'administratorEmail')->with('administrator_id', $administrator)
                ->withInput($request->except(['current_password', 'code']));
        }

        return redirect()->to(route('admin.tenants.show', $tenant).'#administrator-email')
            ->with('administrator_id', $administrator)->with('administrator_email_challenge', $challenge)
            ->with('status', 'A security code was sent to your registered superadmin email.')
            ->withInput($request->except(['current_password', 'code']));
    }

    public function __invoke(UpdateAdministratorEmailRequest $request, Tenant $tenant, int $administrator, UpdateAdministratorEmail $update): RedirectResponse
    {
        try {
            $update->update($tenant, $administrator, $request->user('central'), $request->validated());
        } catch (ValidationException $error) {
            return redirect()->to(route('admin.tenants.show', $tenant).'#administrator-email')
                ->withErrors($error->errors(), 'administratorEmail')->with('administrator_id', $administrator)
                ->withInput($request->except(['current_password', 'code']));
        } catch (Throwable $error) {
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }

            return redirect()->to(route('admin.tenants.show', $tenant).'#administrator-email')
                ->withErrors(['email' => 'The email change could not be completed. Reload this page and retry the pending change.'], 'administratorEmail')
                ->with('administrator_id', $administrator)->withInput($request->except(['current_password', 'code']));
        }

        return redirect()->to(route('admin.tenants.show', $tenant).'#administrator-email')->with('success', 'Confirmation sent to the proposed new email. The current login email stays active until it is confirmed.');
    }
}
