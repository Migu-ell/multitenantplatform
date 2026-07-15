<?php

namespace App\Providers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLog;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RepairJobPolicy;
use App\Policies\SaleItemPolicy;
use App\Policies\SalePolicy;
use App\Policies\StockLogPolicy;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Sale::class, SalePolicy::class);
        Gate::policy(SaleItem::class, SaleItemPolicy::class);
        Gate::policy(RepairJob::class, RepairJobPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(StockLog::class, StockLogPolicy::class);

        RateLimiter::for('tenant-writes', fn (Request $request) => Limit::perMinute(60)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('sales', fn (Request $request) => Limit::perMinute(30)->by($this->tenantUserKey($request))
        );

        RateLimiter::for('imports', fn (Request $request) => [
            Limit::perHour(2)->by($this->tenantUserKey($request)),
            Limit::perDay(5)->by($this->tenantUserKey($request)),
        ]);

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
