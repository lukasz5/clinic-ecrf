<?php

namespace App\Http\Controllers;

use App\Models\SoftFreeze;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\SoftFreezeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SoftFreezeController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, SoftFreezeService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $data = $request->validate([
            'scope_type' => ['required', 'in:study,subject,form'],
            'subject_id' => ['required_if:scope_type,subject', 'nullable', 'integer'],
            'crf_form_instance_id' => ['required_if:scope_type,form', 'nullable', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:3000'],
        ]);
        $service->create(
            $study,
            $data['scope_type'],
            isset($data['subject_id']) ? (int) $data['subject_id'] : null,
            isset($data['crf_form_instance_id']) ? (int) $data['crf_form_instance_id'] : null,
            $data['reason'],
            $request->user(),
            $request,
        );

        return back()->with('status', 'Tymczasowa blokada danych została włączona.');
    }

    public function release(Request $request, SoftFreeze $freeze, ClinicalAccessService $access, SoftFreezeService $service): RedirectResponse
    {
        $freeze->loadMissing('study');
        $access->assertStudy($request->user(), $freeze->study, 'data.lock');
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:3000']]);
        $service->release($freeze, $data['reason'], $request->user(), $request);

        return back()->with('status', 'Tymczasowa blokada danych została zwolniona.');
    }
}
