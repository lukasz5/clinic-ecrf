<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Operations\OperationalReadiness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OperationalReadinessController extends Controller
{
    public function __invoke(Request $request, OperationalReadiness $readiness): JsonResponse
    {
        $token = (string) config('operations.readiness.token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);
        $cacheSeconds = max(0, (int) config('operations.readiness.cache_seconds', 15));
        $cacheKey = 'clinic:operations:readiness:v2:'.hash('sha256', (string) config('operations.release'));
        $result = $cacheSeconds > 0
            ? Cache::remember($cacheKey, $cacheSeconds, fn (): array => $readiness->check())
            : $readiness->check();
        $checks = collect($result['checks'])->map(function (array $check): array {
            $public = ['status' => $check['status']];

            return app()->environment('production') ? $public : $public + [
                'message' => $check['message'],
                'meta' => $check['meta'],
            ];
        });

        return response()->json([
            'status' => $result['ready'] ? 'ready' : 'not_ready',
            'service' => 'clinic-ecrf',
            'release' => $result['release'],
            'checked_at' => $result['checked_at'],
            'checks' => $checks,
        ], $result['ready'] ? 200 : 503)->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Authorization',
        ]);
    }
}
