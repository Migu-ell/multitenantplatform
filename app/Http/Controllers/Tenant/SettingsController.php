<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Tenancy\ReadTenantDatabaseUsage;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Auth\AdministratorEmailConfirmation;
use App\Support\Tenancy\StockMovementThreshold;
use App\Support\Tenancy\StockReviewRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(Request $request, ReadTenantDatabaseUsage $databaseUsage): View
    {
        $user = $request->user('web');
        $data = ['user' => $user, 'role' => $user->role];
        if ($user->role !== 'shop_admin') {
            return view('app.settings.index', $data);
        }

        $presets = config('tenant_appearance.presets');
        $selected = tenant('ui_theme');

        return view('app.settings.index', $data + [
            'subscriptionTier' => tenant()->effectiveSubscriptionTier(),
            'extraGigabytes' => tenant()->extraStorageGigabytes(),
            'storageUsage' => $databaseUsage->read(tenant()),
            'challengeId' => $request->session()->get('password_change_challenge'),
            'recipientEmail' => $user->email,
            'emailConfirmationPending' => AdministratorEmailConfirmation::context(tenant()),
            'presets' => $presets,
            'movementThreshold' => StockMovementThreshold::current(),
            'stockReview' => StockReviewRules::current(),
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

    public function updateStockMovement(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')?->role === 'shop_admin', 403);
        $validated = $request->validate([
            'stock_movement_threshold' => ['required', 'integer', 'min:'.StockMovementThreshold::MIN, 'max:'.StockMovementThreshold::MAX],
        ]);

        DB::connection('central')->transaction(function () use ($validated): void {
            $fresh = Tenant::query()->whereKey(tenant('id'))->lockForUpdate()->firstOrFail();
            $fresh->setAttribute('stock_movement_threshold', (int) $validated['stock_movement_threshold']);
            $fresh->save();
        });

        return redirect()->route('app.settings.index')->with('success', 'Stock movement setting updated.');
    }

    public function updateStockReview(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')?->role === 'shop_admin', 403);
        $data = $request->validate([
            'stock_age_days' => ['required', 'integer', 'min:1', 'max:'.StockReviewRules::MAX_DAYS],
            'expiry_warning_days' => ['required', 'integer', 'min:0', 'max:'.StockReviewRules::MAX_DAYS],
        ]);

        DB::connection('central')->transaction(function () use ($data): void {
            $shop = Tenant::query()->whereKey(tenant('id'))->lockForUpdate()->firstOrFail();
            foreach ($data as $key => $value) {
                $shop->setAttribute($key, (int) $value);
            }
            $shop->save();
        });

        return redirect()->route('app.settings.index')->with('success', 'Stock age and expiry settings saved.');
    }
}
