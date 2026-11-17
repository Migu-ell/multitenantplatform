<?php

declare(strict_types=1);

namespace App\Actions\Dashboard;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RepairJob;
use App\Models\RmaClaim;
use App\Models\Sale;
use App\Models\StockLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class BuildTenantPageSummary
{
    public const TIME_ZONE = 'Asia/Manila';

    /** @return list<array{label: string, value: string, description: string}> */
    public function forPage(string $page, ?User $user = null, ?CarbonImmutable $monthStart = null): array
    {
        $now = CarbonImmutable::now(self::TIME_ZONE);
        $start = $now->startOfDay()->utc();
        $end = $now->addDay()->startOfDay()->utc();

        return match ($page) {
            'products' => $this->products($start, $end),
            'sales' => $this->sales($start, $end, $user),
            'quotations' => $this->quotations($start, $end, $now),
            'repairs' => $this->repairs($start, $end, $user),
            'warranty' => $this->warranty($start, $end),
            'customers' => $this->customers($start, $end),
            'staff' => $this->staff($now->startOfMonth()->utc(), $now->startOfMonth()->addMonth()->utc()),
            'analytics' => $this->analytics($start, $end),
            'dashboard' => $user?->role === 'technician'
                ? (tenant()->allowsRepairs() ? $this->repairs($start, $end, $user) : [])
                : $this->dashboard($monthStart ?? $now->startOfMonth(), $user),
            default => [],
        };
    }

    private function products(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            $this->stat('Active Products', Product::query()->where('is_active', true)->where('is_draft', false)->count(), 'Available in this shop'),
            $this->stat('Low Stock', Product::query()->where('is_active', true)->where('is_draft', false)->where('tracks_stock', true)->whereColumn('stock', '<=', 'low_stock_threshold')->count(), 'At or below the alert threshold'),
            $this->stat('Stock Moves Today', StockLog::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), 'Recorded today'),
        ];
    }

    private function sales(CarbonImmutable $start, CarbonImmutable $end, ?User $user): array
    {
        $query = Sale::query()->occurredBetween($start, $end);
        if ($user?->role === 'cashier') {
            $query->where('cashier_id', $user->id);
        }

        return [
            $this->stat('Sales Today', $query->count(), 'Transactions today'),
            $this->stat('Sales Value Today', $this->money((clone $query)->sum('total_amount')), 'Based on sale occurrence time'),
        ];
    }

    private function quotations(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $now): array
    {
        $today = Quotation::query()->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $pending = Quotation::query()->where('status', 'draft')->where(function (Builder $query) use ($now): void {
            $query->whereNull('valid_until')->orWhereDate('valid_until', '>=', $now->toDateString());
        });

        return [
            $this->stat('Quotations Today', $today->count(), 'Created today'),
            $this->stat('Quote Value Today', $this->money((clone $today)->sum('total_amount')), 'Saved quotation totals'),
            $this->stat('Pending Quotations', $pending->count(), 'Drafts still within validity'),
        ];
    }

    private function repairs(CarbonImmutable $start, CarbonImmutable $end, ?User $user): array
    {
        $base = RepairJob::query();
        if ($user?->role === 'technician') {
            $base->where('technician_id', $user->id);
        }

        return [
            $this->stat('Requests Today', (clone $base)->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), 'New repair requests'),
            $this->stat('In Progress', (clone $base)->where('status', 'in_progress')->count(), 'Currently under repair'),
            $this->stat('Ready for Pickup', (clone $base)->where('status', 'released')->count(), 'Repair finished; awaiting customer collection'),
        ];
    }

    private function warranty(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            $this->stat('Claims Today', RmaClaim::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), 'New warranty requests'),
            $this->stat('Pending Claims', RmaClaim::query()->where('status', 'pending')->count(), 'Awaiting resolution'),
            $this->stat('Resolved Today', RmaClaim::query()->where('resolved_at', '>=', $start)->where('resolved_at', '<', $end)->count(), 'Claims given an outcome today'),
        ];
    }

    private function customers(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            $this->stat('Total Customers', Customer::query()->count(), 'Customer records in this shop'),
            $this->stat('New Today', Customer::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), 'Added today'),
        ];
    }

    private function staff(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $staff = User::query()->whereIn('role', User::STAFF_ROLES);

        return [
            $this->stat('Active Staff', (clone $staff)->where('is_active', true)->count(), 'Cashiers, technicians and inventory clerks'),
            $this->stat('New This Month', (clone $staff)->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), 'Added this month'),
            $this->stat('Inactive Staff', (clone $staff)->where('is_active', false)->count(), 'Accounts currently disabled'),
        ];
    }

    private function analytics(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $sales = Sale::query()->occurredBetween($start, $end);

        return [
            $this->stat('Sales Today', $sales->count(), 'Transactions today'),
            $this->stat('Revenue Today', $this->money((clone $sales)->sum('total_amount')), 'Based on sale occurrence time'),
            $this->stat('Low Stock', Product::query()->where('is_active', true)->where('is_draft', false)->where('tracks_stock', true)->whereColumn('stock', '<=', 'low_stock_threshold')->count(), 'Products needing attention'),
        ];
    }

    private function dashboard(CarbonImmutable $monthStart, ?User $user): array
    {
        $start = $monthStart->startOfMonth()->utc();
        $end = $monthStart->addMonth()->startOfMonth()->utc();
        $sales = Sale::query()->occurredBetween($start, $end);
        if ($user?->role === 'cashier') {
            $sales->where('cashier_id', $user->id);

            return [
                $this->stat('Sales This Month', $sales->count(), $monthStart->format('F Y').' transactions'),
                $this->stat('Revenue This Month', $this->money((clone $sales)->sum('total_amount')), $monthStart->format('F Y').' revenue'),
            ];
        }

        return [
            $this->stat('Sales This Month', $sales->count(), $monthStart->format('F Y').' transactions'),
            $this->stat('Revenue This Month', $this->money((clone $sales)->sum('total_amount')), $monthStart->format('F Y').' revenue'),
            $this->stat('New Customer Profiles', Customer::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), 'Added in '.$monthStart->format('F Y')),
            ...(tenant()->allowsRepairs() ? [
                $this->stat('Repair Requests', RepairJob::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(), $monthStart->format('F Y').' intake'),
            ] : []),
        ];
    }

    private function stat(string $label, int|string $value, string $description): array
    {
        return ['label' => $label, 'value' => (string) $value, 'description' => $description];
    }

    private function money(mixed $amount): string
    {
        return '₱'.number_format((float) $amount, 2);
    }
}
