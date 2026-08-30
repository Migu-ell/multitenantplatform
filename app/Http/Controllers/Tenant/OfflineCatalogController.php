<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\Sales\BuildOfflineCatalogAction;
use App\Http\Controllers\Controller;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class OfflineCatalogController extends Controller
{
    public function __invoke(BuildOfflineCatalogAction $buildOfflineCatalog): JsonResponse
    {
        Gate::authorize('create', Sale::class);

        $response = response()->json($buildOfflineCatalog->execute());
        $response->headers->set('Cache-Control', 'no-cache, private, no-store');

        return $response;
    }
}
