<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Tenant\AnalyticsController;
use App\Http\Controllers\Tenant\CustomerController;
use App\Http\Controllers\Tenant\DashboardController;
use App\Http\Controllers\Tenant\DashboardSnapshotController;
use App\Http\Controllers\Tenant\ImportController;
use App\Http\Controllers\Tenant\OfflineCatalogController;
use App\Http\Controllers\Tenant\OfflineSaleSyncController;
use App\Http\Controllers\Tenant\ProductController;
use App\Http\Controllers\Tenant\RepairJobController;
use App\Http\Controllers\Tenant\SaleController;
use App\Http\Controllers\Tenant\SettingsController;
use App\Http\Controllers\Tenant\StaffController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest:web')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::middleware(['auth:web', 'tenant.user'])->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('verify-email', EmailVerificationPromptController::class)->name('verification.notice');
    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');
    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');
    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);
    Route::put('password', [PasswordController::class, 'update'])->name('password.update');
});

Route::middleware(['auth:web', 'tenant.user'])->name('app.')->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::middleware('role:shop_admin')->group(function (): void {
        Route::get('/dashboard/snapshot', DashboardSnapshotController::class)
            ->middleware('throttle:dashboard-snapshots')
            ->name('dashboard.snapshot');
        Route::resource('products', ProductController::class)
            ->except(['show'])
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:tenant-writes');
        Route::resource('customers', CustomerController::class)
            ->except(['show'])
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:tenant-writes');
        Route::get('/import', [ImportController::class, 'form'])->name('products.import.form');
        Route::post('/import', [ImportController::class, 'import'])
            ->middleware('throttle:import-uploads')
            ->name('products.import');
        Route::get('/import/template', [ImportController::class, 'template'])
            ->name('products.import.template');
        Route::get('/import/{batch}/mapping', [ImportController::class, 'mapping'])
            ->middleware('throttle:import-reads')
            ->name('products.import.mapping');
        Route::post('/import/{batch}/prepare', [ImportController::class, 'prepare'])
            ->middleware('throttle:imports')
            ->name('products.import.prepare');
        Route::get('/import/{batch}', [ImportController::class, 'show'])
            ->middleware('throttle:import-reads')
            ->name('products.import.show');
        Route::post('/import/{batch}/confirm', [ImportController::class, 'confirm'])
            ->middleware('throttle:imports')
            ->name('products.import.confirm');
        Route::get('/import/{batch}/status', [ImportController::class, 'status'])
            ->middleware('throttle:import-reads')
            ->name('products.import.status');
        Route::get('/import/{batch}/report', [ImportController::class, 'report'])
            ->middleware('throttle:import-reads')
            ->name('products.import.report');
        Route::resource('staff', StaffController::class)
            ->except(['show'])
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:tenant-writes');
        Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('/analytics/forecast', [AnalyticsController::class, 'forecast'])
            ->name('analytics.forecast');
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings/appearance', [SettingsController::class, 'updateAppearance'])
            ->middleware('throttle:tenant-writes')
            ->name('settings.appearance.update');
    });

    Route::middleware('role:shop_admin,cashier')->group(function (): void {
        Route::get('/sales/offline-catalog', OfflineCatalogController::class)
            ->middleware('throttle:offline-catalog')
            ->name('sales.offline-catalog');
        Route::post('/sales/offline-sync', OfflineSaleSyncController::class)
            ->middleware('throttle:sales')
            ->name('sales.offline-sync');
        Route::resource('sales', SaleController::class)
            ->except(['show'])
            ->middlewareFor('store', 'throttle:sales');
    });

    Route::middleware('role:shop_admin,technician')->group(function (): void {
        Route::resource('repair-jobs', RepairJobController::class)
            ->except(['show'])
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:tenant-writes');
    });
});
