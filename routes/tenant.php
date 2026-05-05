<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\DashboardController;
use App\Http\Controllers\Tenant\ProductController;
use App\Http\Controllers\Tenant\CustomerController;
use App\Http\Controllers\Tenant\SaleController;
use App\Http\Controllers\Tenant\RepairJobController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use Illuminate\Support\Facades\Route;

// Tenant auth routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->name('logout');

// Protected tenant routes
Route::middleware(['auth', 'tenant.user'])->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('tenant.dashboard');

    Route::middleware('role:shop_admin')->group(function () {
        Route::resource('products', ProductController::class);
        Route::resource('customers', CustomerController::class);
        Route::get('/import', [\App\Http\Controllers\Tenant\ImportController::class, 'form'])
        ->name('products.import.form');
        Route::post('/import', [\App\Http\Controllers\Tenant\ImportController::class, 'import'])
        ->name('products.import');
    });

    Route::middleware('role:shop_admin,cashier')->group(function () {
        Route::resource('sales', SaleController::class);
    });

    Route::middleware('role:shop_admin,technician')->group(function () {
        Route::resource('repair-jobs', RepairJobController::class);
    });

});