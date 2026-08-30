<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Actions\Sales\SyncOfflineSaleAction;
use App\Exceptions\Sales\OfflineSaleConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\SyncOfflineSaleRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;

final class OfflineSaleSyncController extends Controller
{
    public function __invoke(
        SyncOfflineSaleRequest $request,
        SyncOfflineSaleAction $syncOfflineSale,
    ): JsonResponse {
        $cashier = $request->user();
        abort_unless($cashier instanceof User, 401);

        try {
            $result = $syncOfflineSale->execute($request->validated(), $cashier);
        } catch (OfflineSaleConflict $conflict) {
            return response()->json(
                $conflict->responsePayload((string) $request->validated('client_operation_id')),
                409,
            );
        }

        return response()->json(
            ['data' => $result->responseData()],
            $result->replayed ? 200 : 201,
        );
    }
}
