<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboard;
use App\Http\Controllers\SuperAdmin\ProvisioningSnapshotController;
use App\Http\Controllers\SuperAdmin\ReportController;
use App\Http\Controllers\SuperAdmin\SettingsController;
use App\Http\Controllers\SuperAdmin\TenantController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Central application
|--------------------------------------------------------------------------
|
| Every central route is host-constrained. This prevents a tenant hostname
| from ever reaching platform administration or registration endpoints.
|
*/
Route::domain(config('app.central_domain', 'localhost'))->group(function (): void {
    Route::view('/', 'welcome')->name('landing');

    Route::middleware('guest:central')->group(function (): void {
        Route::get('/admin/login', [AuthenticatedSessionController::class, 'create'])
            ->name('admin.login');
        Route::post('/admin/login', [AuthenticatedSessionController::class, 'store']);

        Route::get('/register', fn () => view('register-shop'))->name('register');
        Route::post('/register', fn () => back()->with(
            'status',
            'Self-service workspace provisioning is temporarily unavailable. Please contact the platform administrator.'
        ))->middleware('throttle:registration')->name('register.submit');
    });

    Route::middleware(['auth:central', 'role:super_admin'])
        ->prefix('admin')
        ->name('admin.')
        ->group(function (): void {
            Route::get('/dashboard', [SuperAdminDashboard::class, 'index'])->name('dashboard');
            Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
            Route::get('/tenants/provisioning-snapshot', ProvisioningSnapshotController::class)
                ->name('tenants.provisioning-snapshot');
            Route::post('tenants/{tenant}/repair', [TenantController::class, 'repair'])
                ->middleware('throttle:central-admin-writes')
                ->name('tenants.repair');
            Route::resource('tenants', TenantController::class)
                ->middlewareFor(['store', 'update', 'destroy'], 'throttle:central-admin-writes');
        });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:central')
        ->name('admin.logout');
});
