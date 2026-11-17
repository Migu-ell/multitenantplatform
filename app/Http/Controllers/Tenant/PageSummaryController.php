<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PageSummaryController extends Controller
{
    private const PAGE_ROLES = [
        'products' => ['shop_admin', 'inventory_clerk'],
        'sales' => ['shop_admin', 'cashier'],
        'quotations' => ['shop_admin', 'cashier'],
        'repairs' => ['shop_admin', 'technician'],
        'warranty' => ['shop_admin'],
        'customers' => ['shop_admin'],
        'staff' => ['shop_admin'],
        'analytics' => ['shop_admin'],
        'dashboard' => ['shop_admin', 'cashier', 'technician'],
    ];

    public function __invoke(Request $request, string $page, BuildTenantPageSummary $summary): JsonResponse
    {
        abort_unless(isset(self::PAGE_ROLES[$page]), 404);
        $user = $request->user();
        abort_unless($user && in_array($user->role, self::PAGE_ROLES[$page], true), 403);
        abort_if(in_array($page, ['repairs', 'warranty'], true) && ! tenant()->allowsRepairs(), 403);
        abort_if($page === 'analytics' && ! tenant()->allowsAnalytics(), 403);

        $validated = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $now = CarbonImmutable::now(BuildTenantPageSummary::TIME_ZONE);
        $monthStart = isset($validated['month']) && $page === 'dashboard'
            ? CarbonImmutable::createFromFormat('!Y-m', $validated['month'], BuildTenantPageSummary::TIME_ZONE)->startOfMonth()
            : null;

        return response()->json([
            'data' => $summary->forPage($page, $user, $monthStart),
            'meta' => [
                'business_date' => $now->toDateString(),
                'time_zone' => BuildTenantPageSummary::TIME_ZONE,
                'snapshot_at' => $now->toIso8601String(),
                'poll_after_seconds' => 30,
            ],
        ])->withHeaders([
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }
}
