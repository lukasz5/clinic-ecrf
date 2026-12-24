<?php

namespace App\Http\Controllers;

use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Crf\CrfRepeatingGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CrfRepeatingGroupController extends Controller
{
    public function store(
        Request $request,
        CrfFormInstance $instance,
        string $groupPath,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfRepeatingGroupService $service,
    ): JsonResponse|RedirectResponse {
        $instance->loadMissing('visit.subject');
        $access->assertSubject($request->user(), $instance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($instance->visit->subject);
        $data = $request->validate([
            'data' => ['required', 'array'],
            'expected_instance_revision' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $row = $service->create(
            $instance,
            $groupPath,
            $data['data'],
            $data['expected_instance_revision'],
            $data['reason'] ?? null,
            $request->user(),
            $request,
        );

        return $request->expectsJson()
            ? response()->json($row, 201)
            : back()->with('status', 'Wiersz grupy został dodany.');
    }

    public function update(
        Request $request,
        CrfRepeatingGroupRow $row,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfRepeatingGroupService $service,
    ): JsonResponse|RedirectResponse {
        $row->loadMissing('formInstance.visit.subject');
        $access->assertSubject($request->user(), $row->formInstance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($row->formInstance->visit->subject);
        $data = $request->validate([
            'data' => ['required', 'array'],
            'expected_row_revision' => ['required', 'integer', 'min:1'],
            'expected_instance_revision' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $updated = $service->update(
            $row,
            $data['data'],
            $data['expected_row_revision'],
            $data['expected_instance_revision'],
            $data['reason'],
            $request->user(),
            $request,
        );

        return $request->expectsJson()
            ? response()->json($updated)
            : back()->with('status', 'Wiersz grupy został zaktualizowany.');
    }

    public function tombstone(
        Request $request,
        CrfRepeatingGroupRow $row,
        ClinicalAccessService $access,
        OperationalGate $gate,
        CrfRepeatingGroupService $service,
    ): JsonResponse|RedirectResponse {
        $row->loadMissing('formInstance.visit.subject');
        $access->assertSubject($request->user(), $row->formInstance->visit->subject, 'data.capture');
        $gate->assertCaptureAllowed($row->formInstance->visit->subject);
        $data = $request->validate([
            'expected_row_revision' => ['required', 'integer', 'min:1'],
            'expected_instance_revision' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $updated = $service->tombstone(
            $row,
            $data['expected_row_revision'],
            $data['expected_instance_revision'],
            $data['reason'],
            $request->user(),
            $request,
        );

        return $request->expectsJson()
            ? response()->json($updated)
            : back()->with('status', 'Wiersz grupy otrzymał nieodwracalny tombstone.');
    }
}
