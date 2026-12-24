<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class LivenessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'alive',
            'service' => 'clinic-ecrf',
            'release' => (string) config('operations.release', 'development'),
        ])->header('Cache-Control', 'no-store');
    }
}
