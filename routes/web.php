<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboard;
use App\Http\Controllers\SuperAdmin\TenantController;
use Illuminate\Support\Facades\Route;

// -----------------------------------------------
// PUBLIC
// -----------------------------------------------
Route::get('/', function () {
    $centralDomains = config('tenancy.central_domains', []);
    $host = request()->getHost();
    $loginRoute = in_array($host, $centralDomains, true) ? 'admin.login' : 'login';

    return redirect()->route($loginRoute);
});

// -----------------------------------------------
// SUPER ADMIN ROUTES
// -----------------------------------------------
Route::middleware(['auth', 'role:super_admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', [SuperAdminDashboard::class, 'index'])
            ->name('dashboard');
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