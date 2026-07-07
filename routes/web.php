<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboard;
use App\Http\Controllers\SuperAdmin\TenantController;
use App\Models\Tenant as TenantModel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// -----------------------------------------------
// PUBLIC
// -----------------------------------------------
Route::get('/', function () {
    return view('welcome');
})->name('landing');


foreach (config('tenancy.central_domains', []) as $centralDomain) {
    Route::domain($centralDomain)->middleware('guest')->group(function () {
        Route::get('/login', [AuthenticatedSessionController::class, 'create']);
        Route::post('/login', [AuthenticatedSessionController::class, 'store']);
    });
}
Route::get('/register', function () {
    return view('register-shop');
})->name('register');

Route::post('/register', function (Request $request) {
    $validated = $request->validate([
        'shop_name'        => ['required', 'string', 'max:100', 'unique:tenants,shop_name'],
        'owner_name'       => ['required', 'string', 'max:100'],
        'email'            => ['required', 'email', 'max:255', 'unique:tenants,email', 'unique:users,email'],
        'phone_number'     => ['nullable', 'string', 'max:20'],
        'business_address' => ['nullable', 'string', 'max:255'],
        'password'         => ['required', 'confirmed', 'min:8'],
        'message'          => ['nullable', 'string', 'max:1000'],
    ]);

    $shopSlug = Str::slug($validated['shop_name']) ?: 'shop';
    $tenantId = $shopSlug . '-' . Str::lower(Str::random(5));
    $centralDomain = config('app.central_domain') ?: 'localhost';

    $tenant = TenantModel::create([
        'id'           => $tenantId,
        'shop_name'    => $validated['shop_name'],
        'owner_name'   => $validated['owner_name'],
        'email'        => $validated['email'],
        'phone_number' => $validated['phone_number'] ?? null,
        'status'       => 'inactive',
        'data'         => [
            'business_address' => $validated['business_address'] ?? null,
            'registration_note' => $validated['message'] ?? null,
            'registration_source' => 'public_landing_page',
            'submitted_at' => now()->toISOString(),
        ],
    ]);

    $tenant->domains()->create([
        'domain' => $tenantId . '.' . $centralDomain,
    ]);

    User::create([
        'tenant_id' => $tenant->id,
        'name'      => $validated['owner_name'],
        'email'     => $validated['email'],
        'password'  => Hash::make($validated['password']),
        'role'      => 'shop_admin',
        'is_active' => false,
    ]);

    return redirect()->route('register')
        ->with('success', 'Your shop registration has been received. The platform admin can review and activate your tenant workspace.');
})->name('register.submit');

// -----------------------------------------------
// SUPER ADMIN ROUTES
// -----------------------------------------------
Route::middleware(['auth', 'role:super_admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', [SuperAdminDashboard::class, 'index'])
            ->name('dashboard');
        Route::get('/reports', [\App\Http\Controllers\SuperAdmin\ReportController::class, 'index'])
            ->name('reports.index');
        Route::get('/reports/export', [\App\Http\Controllers\SuperAdmin\ReportController::class, 'export'])
            ->name('reports.export');
        Route::get('/settings', [\App\Http\Controllers\SuperAdmin\SettingsController::class, 'index'])
            ->name('settings.index');
        Route::post('tenants/{tenant}/repair', [TenantController::class, 'repair'])
            ->name('tenants.repair');
        Route::resource('tenants', TenantController::class);
    });

// -----------------------------------------------
// AUTH ROUTES (Breeze)
// -----------------------------------------------
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';