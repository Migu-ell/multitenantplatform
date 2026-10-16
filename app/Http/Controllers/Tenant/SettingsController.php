<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(): View
    {
        $presets = config('tenant_appearance.presets');
        $selected = tenant('ui_theme');

        return view('app.settings.index', [
            'presets' => $presets,
            'selectedTheme' => is_string($selected) && array_key_exists($selected, $presets)
                ? $selected
                : config('tenant_appearance.default'),
            'quotationPlatformCredit' => (bool) tenant('quotation_platform_credit'),
        ]);
    }

    public function updateAppearance(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'theme' => ['required', 'string', Rule::in(array_keys(config('tenant_appearance.presets')))],
            'quotation_platform_credit' => ['sometimes', 'boolean'],
        ]);

        tenant()->setAttribute('ui_theme', $validated['theme']);
        tenant()->setAttribute('quotation_platform_credit', $request->boolean('quotation_platform_credit'));
        tenant()->save();

        return redirect()->route('app.settings.index')->with('success', 'Shop settings updated.');
    }
}
