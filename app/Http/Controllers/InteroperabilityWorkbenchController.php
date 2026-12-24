<?php

namespace App\Http\Controllers;

use App\Models\ClinicalMappingVersion;
use App\Models\ClinicalReconciliationItem;
use App\Models\CrfFormInstance;
use App\Models\InboundClinicalMessage;
use App\Models\Study;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class InteroperabilityWorkbenchController extends Controller
{
    public function __invoke(Request $request, Study $study, ClinicalAccessService $access): View
    {
        $access->assertStudy($request->user(), $study, 'data.lock');
        $study->load(['integrations' => fn ($query) => $query->orderBy('name'), 'forms' => fn ($query) => $query->where('status', 'published')->orderBy('code')->orderByDesc('version')]);

        return view('studies.interoperability', [
            'study' => $study,
            'messages' => InboundClinicalMessage::query()
                ->whereHas('integration', fn ($query) => $query->where('study_id', $study->id))
                ->latest('received_at')->limit(100)->get(),
            'mappings' => ClinicalMappingVersion::query()
                ->where('study_id', $study->id)->with(['integration', 'form'])->orderByDesc('id')->get(),
            'reconciliations' => ClinicalReconciliationItem::query()
                ->where('study_id', $study->id)->with(['message', 'mapping', 'subject', 'formInstance'])->latest()->limit(100)->get(),
            'instances' => CrfFormInstance::query()
                ->where('study_id', $study->id)
                ->with(['form', 'visit.subject'])->orderByDesc('id')->limit(250)->get(),
        ]);
    }
}
