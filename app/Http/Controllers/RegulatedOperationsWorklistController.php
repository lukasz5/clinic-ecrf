<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Services\Regulated\RegulatedOperationsWorklistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class RegulatedOperationsWorklistController extends Controller
{
    public function index(
        Request $request,
        Study $study,
        RegulatedOperationsWorklistService $worklists,
    ): Response {
        $catalog = $worklists->catalog($study, $request->user());
        $requested = $request->query('resource');
        abort_unless($requested === null || (is_string($requested) && strlen($requested) <= 100), 422);
        $selected = $requested ?: ($catalog['resources'][0]['key'] ?? null);
        $page = $selected !== null
            ? $worklists->paginate(
                $study,
                $request->user(),
                $selected,
                $request->integer('per_page', 25),
                $request->integer('page', 1),
            )
            : null;

        return response()->view('studies.regulated-operations', [
            'study' => $study,
            'profile' => $catalog['profile'],
            'resourceGroups' => collect($catalog['resources'])->groupBy('group'),
            'selectedResource' => $selected,
            'resource' => $page['resource'] ?? null,
            'records' => $page['paginator'] ?? null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function worklist(
        Request $request,
        Study $study,
        RegulatedOperationsWorklistService $worklists,
    ): JsonResponse {
        return response()->json(
            $worklists->catalog($study, $request->user()),
            200,
            ['Cache-Control' => 'no-store, private'],
        );
    }

    public function resources(
        Request $request,
        Study $study,
        string $resource,
        RegulatedOperationsWorklistService $worklists,
    ): JsonResponse {
        $page = $worklists->paginate(
            $study,
            $request->user(),
            $resource,
            $request->integer('per_page', 25),
            $request->integer('page', 1),
        );

        return response()->json([
            'resource' => $page['resource'],
            'records' => $page['paginator'],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function show(
        Request $request,
        Study $study,
        string $resource,
        string $uuid,
        RegulatedOperationsWorklistService $worklists,
    ): JsonResponse {
        return response()->json(
            $worklists->find($study, $request->user(), $resource, $uuid),
            200,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
