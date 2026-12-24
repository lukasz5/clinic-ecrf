<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\DataManagement\DataManagementDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DataManagementDashboardController extends Controller
{
    public function __invoke(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        DataManagementDashboardService $dashboard,
    ): JsonResponse|View {
        $access->assertStudy($request->user(), $study, 'data.read');
        $data = $dashboard->build($study, $request->user(), $access);

        return $request->expectsJson()
            ? response()->json([
                'study' => ['uuid' => $study->uuid, 'code' => $study->code],
                'site_scope' => $data['site_scope'],
                'metrics' => $data['metrics'],
                'tasks' => $data['tasks'],
                'exports' => $data['exports'],
            ])
            : view('studies.data-management', $data);
    }
}
