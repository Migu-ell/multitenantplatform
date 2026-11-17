<?php

use App\Http\Controllers\Auth\AuthenticatedPageController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailChangeConfirmationController;
use App\Http\Controllers\Auth\TermsAcceptanceController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\SuperAdmin\AdministratorEmailController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboard;
use App\Http\Controllers\SuperAdmin\PasswordController as SuperAdminPasswordController;
use App\Http\Controllers\SuperAdmin\ProvisioningSnapshotController;
use App\Http\Controllers\SuperAdmin\ReportController;
use App\Http\Controllers\SuperAdmin\SettingsController;
use App\Http\Controllers\SuperAdmin\TenantController;
use App\Http\Controllers\SuperAdmin\TenantStorageGrantController;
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
    Route::get('/email-change/confirm/{tenant}/{requestid}', [EmailChangeConfirmationController::class, 'show'])
        ->whereUuid('requestid')->middleware('throttle:30,1')->name('email-change.confirm');
    Route::post('/email-change/confirm/{tenant}/{requestid}', [EmailChangeConfirmationController::class, 'confirm'])
        ->whereUuid('requestid')->middleware('throttle:10,1')->name('email-change.confirm.submit');
    Route::view('/', 'welcome')->name('landing');
    Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
    Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
    Route::view('/register', 'register-shop')->name('register');

    Route::middleware('guest:central')->group(function (): void {
        Route::get('/admin/login', [AuthenticatedSessionController::class, 'create'])
            ->name('admin.login');
        Route::post('/admin/login', [AuthenticatedSessionController::class, 'store']);

        Route::post('/register', fn () => back()->with(
            'status',
            'Self-service workspace provisioning is temporarily unavailable. Please contact the platform administrator.'
        ))->middleware('throttle:registration')->name('register.submit');
    });

    Route::middleware(['auth:central', 'auth.session', 'role:super_admin'])
        ->prefix('admin')
        ->name('admin.')
        ->group(function (): void {
            Route::get('/dashboard', [SuperAdminDashboard::class, 'index'])->name('dashboard');
            Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
            Route::put('/settings/appearance', [SettingsController::class, 'updateAppearance'])
                ->middleware('throttle:central-admin-writes')->name('settings.appearance.update');
            Route::put('/settings/password', [SuperAdminPasswordController::class, 'update'])
                ->middleware('throttle:5,1')->name('settings.password.update');
            Route::get('/settings/password', [SuperAdminPasswordController::class, 'edit'])
                ->name('settings.password.edit');
            Route::get('/tenants/provisioning-snapshot', ProvisioningSnapshotController::class)
                ->name('tenants.provisioning-snapshot');
            Route::post('tenants/{tenant}/storage-grants', TenantStorageGrantController::class)
                ->middleware('throttle:central-admin-writes')->name('tenants.storage-grants.store');
            Route::put('tenants/{tenant}/storage-allowance', [TenantStorageGrantController::class, 'update'])
                ->middleware('throttle:central-admin-writes')->name('tenants.storage-allowance.update');
            Route::post('tenants/{tenant}/repair', [TenantController::class, 'repair'])
                ->middleware('throttle:central-admin-writes')
                ->name('tenants.repair');
            Route::put('tenants/{tenant}/administrators/{administrator}/email', AdministratorEmailController::class)
                ->whereNumber('administrator')->middleware('throttle:5,1')
                ->name('tenants.administrators.email.update');
            Route::post('tenants/{tenant}/administrators/{administrator}/email/code', [AdministratorEmailController::class, 'sendCode'])
                ->whereNumber('administrator')->middleware('throttle:5,1')
                ->name('tenants.administrators.email.code');
            Route::post('tenants/{tenant}/administrators/{administrator}/email/cancel', [AdministratorEmailController::class, 'cancel'])
                ->whereNumber('administrator')->middleware('throttle:5,1')->name('tenants.administrators.email.cancel');
            Route::post('tenants/{tenant}/activate', [TenantController::class, 'activate'])
                ->middleware('throttle:central-admin-writes')->name('tenants.activate');
            Route::delete('tenants/{tenant}/archive', [TenantController::class, 'archive'])
                ->middleware('throttle:central-admin-writes')->name('tenants.archive');
            Route::post('tenants/{tenant}/restore', [TenantController::class, 'restore'])
                ->withTrashed()->middleware('throttle:central-admin-writes')->name('tenants.restore');
            Route::resource('tenants', TenantController::class)
                ->middlewareFor(['store', 'update', 'destroy'], 'throttle:central-admin-writes');
        });

    Route::get('/auth/page-session', AuthenticatedPageController::class)
        ->middleware(['auth:central', 'auth.session', 'role:super_admin'])
        ->name('admin.page-session');

    Route::middleware('auth:central')->group(function (): void {
        Route::get('/legal/accept', [TermsAcceptanceController::class, 'create'])
            ->name('legal.accept');
        Route::post('/legal/accept', [TermsAcceptanceController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('legal.accept.store');
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:central')
        ->name('admin.logout');
});
