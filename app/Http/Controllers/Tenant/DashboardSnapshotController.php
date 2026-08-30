<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildShopAdminDashboardSnapshot;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

final class DashboardSnapshotController extends Controller
{
    public function __invoke(BuildShopAdminDashboardSnapshot $snapshot): JsonResponse
    {
        return response()
            ->json($snapshot->execute())
            ->withHeaders([
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
            ]);
    }
}
