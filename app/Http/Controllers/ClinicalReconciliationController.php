<?php

namespace App\Http\Controllers;

use App\Models\ClinicalMappingVersion;
use App\Models\ClinicalReconciliationItem;
use App\Models\CrfFormInstance;
use App\Models\InboundClinicalMessage;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Clinical\OperationalGate;
use App\Services\Integrations\ClinicalReconciliationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClinicalReconciliationController extends Controller
{
    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        ClinicalReconciliationService $service,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $validated = $request->validate([
            'inbound_clinical_message_id' => ['required', 'integer'],
            'clinical_mapping_version_id' => ['required', 'integer'],
            'crf_form_instance_id' => ['required', 'integer'],
        ]);
        $message = InboundClinicalMessage::query()
            ->whereHas('integration', fn ($query) => $query->where('study_id', $study->id))
            ->findOrFail($validated['inbound_clinical_message_id']);
        $mapping = ClinicalMappingVersion::query()->where('study_id', $study->id)->findOrFail($validated['clinical_mapping_version_id']);
        $instance = CrfFormInstance::query()->where('study_id', $study->id)->findOrFail($validated['crf_form_instance_id']);
        $service->stage($message, $mapping, $instance, $request->user(), $request);

        return back()->with('status', 'Zadanie uzgodnienia danych zostało utworzone. Formularz eCRF nie został jeszcze zmieniony.');
    }

    public function apply(
        Request $request,
        ClinicalReconciliationItem $reconciliation,
        ClinicalAccessService $access,
        OperationalGate $gate,
        ClinicalReconciliationService $service,
    ): RedirectResponse {
        $reconciliation->loadMissing('formInstance.visit.subject');
        $subject = $reconciliation->formInstance?->visit?->subject;
        abort_unless($subject, 404);
        $access->assertSubject($request->user(), $subject, 'data.capture');
        $gate->assertCaptureAllowed($subject);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $service->apply($reconciliation, $request->user(), $validated['reason'], $request);

        return back()->with('status', 'Zweryfikowana wartość została zapisana w formularzu eCRF wraz z informacją o jej źródle.');
    }

    public function reject(
        Request $request,
        ClinicalReconciliationItem $reconciliation,
        ClinicalAccessService $access,
        ClinicalReconciliationService $service,
    ): RedirectResponse {
        $reconciliation->loadMissing('study');
        $access->assertStudy($request->user(), $reconciliation->study, 'data.lock');
        $validated = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $service->reject($reconciliation, $request->user(), $validated['reason'], $request);

        return back()->with('status', 'Zadanie uzgodnienia zostało odrzucone. Formularz eCRF nie został zmieniony.');
    }
}
