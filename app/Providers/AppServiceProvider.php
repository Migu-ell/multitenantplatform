<?php

namespace App\Providers;

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Models\Customer;
use App\Models\HistoricalImportBatch;
use App\Models\InventoryImportBatch;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RepairJob;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockDelivery;
use App\Models\StockLog;
use App\Models\User;
use App\Observers\CaptureTenantActivityChanges;
use App\Policies\CustomerPolicy;
use App\Policies\HistoricalImportBatchPolicy;
use App\Policies\InventoryImportBatchPolicy;
use App\Policies\ProductPolicy;
use App\Policies\QuotationPolicy;
use App\Policies\RepairJobPolicy;
use App\Policies\RmaClaimPolicy;
use App\Policies\SaleItemPolicy;
use App\Policies\SalePolicy;
use App\Policies\StockLogPolicy;
use App\Policies\UserPolicy;
use App\Services\Tenancy\CutoverEvidenceAuthenticator;
use App\Support\Auth\PasswordBrokerConfiguration;
use App\Support\CacheStorageConfiguration;
use App\Support\Tenancy\HostOnlySessionConfiguration;
use App\Support\Tenancy\ProvisioningQueueConfiguration;
use App\Tenancy\MySqlTenantProvisioningLock;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\BusServiceProvider;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        CacheStorageConfiguration::assertValid();
        PasswordBrokerConfiguration::assertValid();

        // Load the deferred provider first so it cannot restore the SQL batch fallback.
        $this->app->register(BusServiceProvider::class);
        foreach ([BatchRepository::class, DatabaseBatchRepository::class] as $repository) {
            $this->app->singleton($repository, static function (): never {
                throw new LogicException('Laravel job batching is retired; use individual queued jobs.');
            });
        }

        $this->app->singleton('password-code.cache', fn ($app) => (new CacheManager($app))->store(config('password_codes.store')));
        $this->app->singleton(MySqlTenantProvisioningLock::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([Product::class, Sale::class, StockLog::class, Quotation::class, RepairJob::class,
            RmaClaim::class, User::class, Customer::class, InventoryImportBatch::class, HistoricalImportBatch::class, StockDelivery::class] as $model) {
            $model::observe(CaptureTenantActivityChanges::class);
        }
        ProvisioningQueueConfiguration::assertValid();
        HostOnlySessionConfiguration::assertValid();
        if (! $this->app->environment(['local', 'testing'])) {
            $this->app->make(CutoverEvidenceAuthenticator::class)->assertConfigured();
        }

        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Quotation::class, QuotationPolicy::class);
        Gate::policy(InventoryImportBatch::class, InventoryImportBatchPolicy::class);
        Gate::policy(HistoricalImportBatch::class, HistoricalImportBatchPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Sale::class, SalePolicy::class);
        Gate::policy(SaleItem::class, SaleItemPolicy::class);
        Gate::policy(RepairJob::class, RepairJobPolicy::class);
        Gate::policy(RmaClaim::class, RmaClaimPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        View::composer('layouts.app', function (\Illuminate\View\View $view): void {
            if (tenancy()->initialized && auth('web')->check()) {
                $view->with('offlineDeviceOwnerKey', $this->app->make(BuildOfflineOwnerKeyAction::class)
                    ->execute(tenant(), auth('web')->user()));
            }
        });
        Gate::policy(StockLog::class, StockLogPolicy::class);

        RateLimiter::for('tenant-writes', fn (Request $request) => Limit::perMinute(60)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('sales', fn (Request $request) => Limit::perMinute(30)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('offline-catalog', fn (Request $request) => Limit::perMinute(60)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('dashboard-snapshots', fn (Request $request) => Limit::perMinute(30)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('forecasts', fn (Request $request) => Limit::perMinute(30)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('import-uploads', fn (Request $request) => [
            Limit::perHour(2)->by($this->tenantUserKey($request)),
            Limit::perDay(5)->by($this->tenantUserKey($request)),
        ]);

        RateLimiter::for('imports', fn (Request $request) => Limit::perMinute(10)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('import-reads', fn (Request $request) => Limit::perMinute(30)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('central-admin-writes', fn (Request $request) => Limit::perMinute(20)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
        );

        RateLimiter::for('registration', fn (Request $request) => Limit::perHour(5)->by($request->ip().'|'.Str::lower((string) $request->input('email')))
        );
    }

    private function tenantUserKey(Request $request): string
    {
        $tenantId = tenancy()->initialized ? (string) tenant('id') : 'no-tenant';
        $userId = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

        return $tenantId.'|'.$userId;
    }
}
