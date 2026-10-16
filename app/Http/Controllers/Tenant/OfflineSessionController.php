<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Http\Controllers\Controller;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class OfflineSessionController extends Controller
{
    public function __invoke(Request $request, BuildOfflineOwnerKeyAction $buildOwnerKey): JsonResponse
    {
        Gate::authorize('create', Sale::class);

        return response()->json(['data' => [
            'owner_key' => $buildOwnerKey->execute(tenant(), $request->user('web')),
            'csrf_token' => $request->session()->token(),
        ]])->header('Cache-Control', 'no-store, private');
    }
}
