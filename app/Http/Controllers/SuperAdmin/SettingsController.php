<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function index(Request $request)
    {
        $presets = config('tenant_appearance.presets');
        $selected = $request->user('central')->ui_theme;

        return view('super-admin.settings.index', [
            'presets' => $presets,
            'selectedTheme' => is_string($selected) && array_key_exists($selected, $presets)
                ? $selected : config('tenant_appearance.default'),
        ]);
    }

    public function updateAppearance(Request $request)
    {
        $data = $request->validate([
            'theme' => ['required', 'string', Rule::in(array_keys(config('tenant_appearance.presets')))],
        ]);
        $request->user('central')->forceFill(['ui_theme' => $data['theme']])->save();

        return redirect()->route('admin.settings.index')->with('success', 'Appearance updated.');
    }
}
