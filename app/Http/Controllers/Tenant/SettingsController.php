<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Auth\AdministratorEmailConfirmation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user('web');
        $data = ['user' => $user, 'role' => $user->role];
        if ($user->role !== 'shop_admin') {
            return view('app.settings.index', $data);
        }

        $presets = config('tenant_appearance.presets');
        $selected = tenant('ui_theme');

        return view('app.settings.index', $data + [
            'challengeId' => $request->session()->get('password_change_challenge'),
            'recipientEmail' => $user->email,
            'emailConfirmationPending' => AdministratorEmailConfirmation::context(tenant()),
            'presets' => $presets,
            'selectedTheme' => is_string($selected) && array_key_exists($selected, $presets)
                ? $selected
                : config('tenant_appearance.default'),
        ]);
    }

    public function updateAppearance(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'theme' => ['required', 'string', Rule::in(array_keys(config('tenant_appearance.presets')))],
        ]);

        DB::connection('central')->transaction(function () use ($validated): void {
            $fresh = Tenant::query()->whereKey(tenant('id'))->lockForUpdate()->firstOrFail();
            $fresh->setAttribute('ui_theme', $validated['theme']);
            $fresh->save();
        });

        return redirect()->route('app.settings.index')->with('success', 'Shop settings updated.');
    }
}
