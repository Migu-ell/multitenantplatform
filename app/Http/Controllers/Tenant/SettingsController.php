<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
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
            'selectedTheme' => array_key_exists($selected, $presets)
                ? $selected
                : config('tenant_appearance.default'),
        ]);
    }

    public function updateAppearance(Request $request): RedirectResponse
    {
        $validated = Validator::make($request->all(), [
            'theme' => ['required', 'string', Rule::in(array_keys(config('tenant_appearance.presets')))],
        ])->validate();

        tenant()->setAttribute('ui_theme', $validated['theme']);
        tenant()->save();

        return redirect()->route('app.settings.index')->with('success', 'Appearance updated for your shop.');
    }
}
