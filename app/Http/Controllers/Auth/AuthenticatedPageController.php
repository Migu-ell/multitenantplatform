<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\Auth\AuthenticatedPageIdentity;
use Illuminate\Http\JsonResponse;

class AuthenticatedPageController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['identity' => AuthenticatedPageIdentity::current()])
            ->header('Cache-Control', 'no-store, private');
    }
}
