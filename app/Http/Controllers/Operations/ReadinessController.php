<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Support\Operations\ApplicationReadiness;
use Illuminate\Http\JsonResponse;

final class ReadinessController extends Controller
{
    public function __invoke(ApplicationReadiness $readiness): JsonResponse
    {
        $result = $readiness->check();

        return response()->json(
            [
                'status' => $result['ready'] ? 'ready' : 'unavailable',
                'checks' => $result['checks'],
            ],
            $result['ready'] ? 200 : 503,
        );
    }
}
