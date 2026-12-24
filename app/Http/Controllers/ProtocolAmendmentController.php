<?php

namespace App\Http\Controllers;

use App\Models\ProtocolAmendment;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\ProtocolAmendmentService;
use App\Support\ClinicalLabels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use JsonException;

class ProtocolAmendmentController extends Controller
{
    public function store(Request $request, Study $study, ClinicalAccessService $access, ProtocolAmendmentService $service): RedirectResponse
    {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $data = $request->validate([
            'to_version' => ['required', 'integer', 'min:2'],
            'title' => ['required', 'string', 'max:255'],
            'summary' => ['required', 'string', 'min:10', 'max:10000'],
            'proposed_snapshot' => ['required'],
            'impact_analysis' => ['required', 'array'],
            'impact_analysis.consent' => ['required', 'string', 'max:3000'],
            'impact_analysis.data_collection' => ['required', 'string', 'max:3000'],
            'impact_analysis.safety' => ['required', 'string', 'max:3000'],
            'impact_analysis.operations' => ['required', 'string', 'max:3000'],
            'impact_analysis.integrations' => ['required', 'string', 'max:3000'],
            'risk_level' => ['required', 'in:low,medium,high,critical'],
            'requires_reconsent' => ['sometimes', 'boolean'],
            'reconsent_due_days' => ['required_if:requires_reconsent,1', 'integer', 'min:1', 'max:365'],
            'consent_document_id' => ['required_if:requires_reconsent,1', 'nullable', 'integer'],
        ]);
        $data['proposed_snapshot'] = $this->decodeObject($data['proposed_snapshot']);
        $data['requires_reconsent'] = $request->boolean('requires_reconsent');
        $amendment = $service->create($study, $data, $request->user(), $request);

        return redirect()->route('profile-a.amendments.show', $amendment)
            ->with('status', 'Poprawka protokołu została utworzona wraz z automatycznym porównaniem zmian.');
    }

    public function show(Request $request, ProtocolAmendment $amendment, ClinicalAccessService $access): View
    {
        $amendment->loadMissing(['study', 'creator', 'testApprover', 'uatApprover', 'productionApprover', 'consentDocument', 'reconsentTasks.subject.site']);
        $access->assertStudy($request->user(), $amendment->study, 'study.read');

        return view('profile-a.amendment', [
            'amendment' => $amendment,
            'canManage' => $access->allowsStudy($request->user(), $amendment->study, 'study.manage'),
            'nextStatus' => ['draft' => 'test', 'test' => 'uat', 'uat' => 'production'][$amendment->status] ?? null,
        ]);
    }

    public function transition(Request $request, ProtocolAmendment $amendment, ClinicalAccessService $access, ProtocolAmendmentService $service): RedirectResponse
    {
        $amendment->loadMissing('study');
        $access->assertStudy($request->user(), $amendment->study, 'study.manage');
        $data = $request->validate([
            'target_status' => ['required', 'in:test,uat,production'],
            'reason' => ['required', 'string', 'min:10', 'max:3000'],
            'password' => ['required_if:target_status,production', 'nullable', 'string'],
        ]);
        $service->transition($amendment, $data['target_status'], $request->user(), $data['reason'], $request, $data['password'] ?? null);

        return back()->with('status', 'Poprawka przeszła do etapu '.ClinicalLabels::status($data['target_status']).'.');
    }

    private function decodeObject(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        try {
            $decoded = json_decode((string) $value, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ValidationException::withMessages(['proposed_snapshot' => 'Nieprawidłowy JSON: '.$exception->getMessage()]);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw ValidationException::withMessages(['proposed_snapshot' => 'Docelowy zapis protokołu musi być obiektem JSON.']);
        }

        return $decoded;
    }
}
