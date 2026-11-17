<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\AuthenticatedPageController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\StaffPasswordController;
use App\Http\Controllers\Auth\TermsAcceptanceController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Tenant\AnalyticsController;
use App\Http\Controllers\Tenant\CustomerController;
use App\Http\Controllers\Tenant\DashboardController;
use App\Http\Controllers\Tenant\DashboardSnapshotController;
use App\Http\Controllers\Tenant\HistoricalImportController;
use App\Http\Controllers\Tenant\ImportController;
use App\Http\Controllers\Tenant\InventoryExportController;
use App\Http\Controllers\Tenant\OfflineCatalogController;
use App\Http\Controllers\Tenant\OfflineSaleSyncController;
use App\Http\Controllers\Tenant\OfflineSessionController;
use App\Http\Controllers\Tenant\PageSummaryController;
use App\Http\Controllers\Tenant\ProductController;
use App\Http\Controllers\Tenant\QuotationController;
use App\Http\Controllers\Tenant\RepairCustomerContactController;
use App\Http\Controllers\Tenant\RepairJobController;
use App\Http\Controllers\Tenant\RmaController;
use App\Http\Controllers\Tenant\SaleController;
use App\Http\Controllers\Tenant\SaleReceiptController;
use App\Http\Controllers\Tenant\SaleReceiptPdfController;
use App\Http\Controllers\Tenant\SalesReportController;
use App\Http\Controllers\Tenant\SettingsController;
use App\Http\Controllers\Tenant\StaffController;
use App\Http\Controllers\Tenant\StockDeliveryController;
use App\Http\Middleware\EnsureHistoricalImportsEnabled;
use Illuminate\Support\Facades\Route;

Route::get('/terms', [LegalController::class, 'terms'])->name('tenant.legal.terms');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('tenant.legal.privacy');

Route::middleware('guest:web')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('reset-password', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::get('reset-password/{token}', fn () => redirect()->route('password.request'));
    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('password.store');
});

Route::middleware(['auth:web', 'tenant.user', 'staff.password.current'])->group(function (): void {
    Route::get('/auth/page-session', AuthenticatedPageController::class)->name('auth.page-session');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/staff-password/change', [StaffPasswordController::class, 'edit'])->name('staff.password.change');
    Route::put('/staff-password', [StaffPasswordController::class, 'update'])
        ->middleware('throttle:10,1')->name('staff.password.update');

    Route::get('/legal/accept', [TermsAcceptanceController::class, 'create'])
        ->name('tenant.legal.accept');
    Route::post('/legal/accept', [TermsAcceptanceController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('tenant.legal.accept.store');

    // Existing offline sales remain replayable during policy renewal only.
    Route::post('/sales/offline-sync', OfflineSaleSyncController::class)
        ->middleware(['terms.accepted:web', 'role:shop_admin,cashier', 'throttle:sales'])
        ->name('app.sales.offline-sync');

    Route::middleware('terms.accepted:web')->group(function (): void {
        Route::get('/page-summary/{page}', PageSummaryController::class)
            ->middleware('throttle:dashboard-snapshots')
            ->name('app.page-summary');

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
        Route::put('password', [PasswordController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
        Route::get('/password/change', [PasswordController::class, 'edit'])->name('password.change');
        Route::post('/password/code', [PasswordController::class, 'sendCode'])->middleware('throttle:5,1')->name('password.code');
        Route::post('/profile/email-code', [ProfileController::class, 'sendEmailCode'])->middleware('throttle:5,1')->name('profile.email.code');
        Route::post('/profile/email-cancel', [ProfileController::class, 'cancelEmailConfirmation'])->middleware('throttle:5,1')->name('profile.email.cancel');
    });
});

Route::middleware(['auth:web', 'tenant.user', 'staff.password.current', 'terms.accepted:web'])->name('app.')->group(function (): void {
    Route::get('/', fn () => redirect()->route('app.dashboard'))->name('home');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/settings', [SettingsController::class, 'index'])
        ->middleware('role:shop_admin,cashier,technician,inventory_clerk')->name('settings.index');

    Route::middleware('role:shop_admin')->group(function (): void {
        Route::middleware('tenant.feature:repairs')->group(function (): void {
            Route::get('/repair-jobs/{repairJob}/customer-contact/{customer}/edit', [RepairCustomerContactController::class, 'edit'])
                ->name('repair-jobs.customer-contact.edit');
            Route::put('/repair-jobs/{repairJob}/customer-contact/{customer}', [RepairCustomerContactController::class, 'update'])
                ->middleware('throttle:tenant-writes')->name('repair-jobs.customer-contact.update');
            Route::get('/rma', [RmaController::class, 'index'])->name('rma.index');
            Route::post('/rma', [RmaController::class, 'store'])->middleware('throttle:tenant-writes')->name('rma.store');
            Route::get('/rma/{claim}', [RmaController::class, 'show'])->name('rma.show');
            Route::post('/rma/{claim}/resolve', [RmaController::class, 'resolve'])->middleware('throttle:tenant-writes')->name('rma.resolve');
            Route::post('/rma/{claim}/note', [RmaController::class, 'note'])->middleware('throttle:tenant-writes')->name('rma.note');
        });
        Route::get('/dashboard/snapshot', DashboardSnapshotController::class)
            ->middleware('throttle:dashboard-snapshots')
            ->name('dashboard.snapshot');
        Route::get('/products/export', InventoryExportController::class)->name('products.export');
        Route::get('/sales/reports', [SalesReportController::class, 'index'])->name('sales.reports.index');
        Route::get('/sales/reports/print', [SalesReportController::class, 'printable'])->name('sales.reports.print');
        Route::get('/sales/reports/csv', [SalesReportController::class, 'csv'])->name('sales.reports.csv');
        Route::resource('products', ProductController::class)
            ->only(['destroy'])
            ->middlewareFor('destroy', 'throttle:tenant-writes');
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
        Route::middleware(EnsureHistoricalImportsEnabled::class)->group(function (): void {
            Route::get('/history-imports', [HistoricalImportController::class, 'index'])->name('history-imports.index');
            Route::get('/history-imports/{batch}', [HistoricalImportController::class, 'show'])
                ->whereUuid('batch')->middleware('throttle:import-reads')->name('history-imports.show');
        });
        Route::resource('staff', StaffController::class)
            ->except(['show'])
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:tenant-writes');
        Route::patch('/staff/{staff}/activate', [StaffController::class, 'activate'])
            ->middleware('throttle:tenant-writes')->name('staff.activate');
        Route::get('/staff/{staff}/password', [StaffController::class, 'password'])->name('staff.password.edit');
        Route::post('/staff/{staff}/password/code', [StaffController::class, 'passwordCode'])->middleware('throttle:5,1')->name('staff.password.code');
        Route::post('/staff/{staff}/password', [StaffController::class, 'resetPassword'])->middleware('throttle:10,1')->name('staff.password.reset');
        Route::middleware('tenant.feature:analytics')->group(function (): void {
            Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
            Route::get('/analytics/forecast', [AnalyticsController::class, 'forecast'])
                ->middleware('throttle:forecasts')
                ->name('analytics.forecast');
            Route::post('/analytics/forecast', [AnalyticsController::class, 'forecast'])
                ->middleware('throttle:forecasts')->name('analytics.forecast.request');
            Route::get('/analytics/forecast/{batchId}/status', [AnalyticsController::class, 'forecastStatus'])
                ->middleware('throttle:forecasts')->name('analytics.forecast.status');
        });
        Route::put('/settings/appearance', [SettingsController::class, 'updateAppearance'])
            ->middleware('throttle:tenant-writes')
            ->name('settings.appearance.update');
        Route::put('/settings/stock-movement', [SettingsController::class, 'updateStockMovement'])
            ->middleware('throttle:tenant-writes')
            ->name('settings.stock-movement.update');
        Route::put('/settings/stock-review', [SettingsController::class, 'updateStockReview'])
            ->middleware('throttle:tenant-writes')->name('settings.stock-review.update');
        Route::post('/products/{product}/deliveries/{delivery}/verify', [StockDeliveryController::class, 'verify'])
            ->middleware('throttle:tenant-writes')->name('deliveries.verify');
        Route::put('/products/{product}/deliveries/{delivery}/clearance', [StockDeliveryController::class, 'clearance'])
            ->middleware('throttle:tenant-writes')->name('deliveries.clearance');
    });

    Route::middleware('role:shop_admin,inventory_clerk')->group(function (): void {
        Route::get('/inventory/deliveries', [StockDeliveryController::class, 'index'])->name('deliveries.index');
        Route::get('/products/{product}/deliveries/{delivery}', [StockDeliveryController::class, 'show'])->name('deliveries.show');
        Route::resource('products', ProductController::class)
            ->only(['index', 'create', 'store', 'edit', 'update'])
            ->middlewareFor(['store', 'update'], 'throttle:tenant-writes');
        Route::post('/products/{product}/stock', [ProductController::class, 'moveStock'])
            ->middleware('throttle:tenant-writes')->name('products.stock');
    });

    Route::middleware('role:shop_admin,cashier')->group(function (): void {
        Route::get('/sales/offline-session', OfflineSessionController::class)
            ->middleware('throttle:offline-catalog')
            ->name('sales.offline-session');
        Route::get('/quotations/create', [QuotationController::class, 'create'])->name('quotations.create');
        Route::post('/quotations', [QuotationController::class, 'store'])
            ->middleware('throttle:tenant-writes')->name('quotations.store');
        Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
        Route::get('/quotations/{quotation}/print', [QuotationController::class, 'print'])->name('quotations.print');
        Route::get('/quotations/{quotation}/pdf', [QuotationController::class, 'pdf'])->name('quotations.pdf');
        Route::post('/quotations/{quotation}/convert', [QuotationController::class, 'convert'])
            ->middleware('throttle:sales')->name('quotations.convert');
        Route::get('/sales/offline-catalog', OfflineCatalogController::class)
            ->middleware('throttle:offline-catalog')
            ->name('sales.offline-catalog');
        Route::get('/sales/{sale}/receipt', SaleReceiptController::class)->name('sales.receipt');
        Route::get('/sales/{sale}/receipt/pdf', SaleReceiptPdfController::class)->name('sales.receipt.pdf');
        Route::resource('sales', SaleController::class)
            ->except(['show'])
            ->middlewareFor('store', 'throttle:sales');
    });

    Route::middleware('role:shop_admin,technician')->group(function (): void {
        Route::resource('repair-jobs', RepairJobController::class)
            ->middleware('tenant.feature:repairs')
            ->middlewareFor(['store', 'update', 'destroy'], 'throttle:tenant-writes');
    });
});
