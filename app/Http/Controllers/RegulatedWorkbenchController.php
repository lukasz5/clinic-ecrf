<?php

namespace App\Http\Controllers;

use App\Models\DeviceIncident;
use App\Models\E2bTransmission;
use App\Models\PerformanceResult;
use App\Models\PvReconciliation;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedDevice;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSpecimen;
use App\Models\RegulatedStudyProfile;
use App\Models\RtmsKit;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Regulated\RegulatedAccessService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RegulatedWorkbenchController extends Controller
{
    public function __invoke(Request $request, Study $study, ClinicalAccessService $clinical, RegulatedAccessService $access): View
    {
        $clinical->assertStudy($request->user(), $study, 'study.read');
        $profile = RegulatedStudyProfile::query()->where('study_id', $study->id)->latest('version')->first();
        $permissions = [
            'pv' => $access->allowsScope($request->user(), $study, 'ctr_pv', RegulatedAccessService::PV_CASE),
            'e2b' => $access->allowsScope($request->user(), $study, 'e2b_r3', RegulatedAccessService::PV_TRANSMIT),
            'rtms' => $access->allowsScope($request->user(), $study, 'rtms', RegulatedAccessService::RTSM_BLINDED),
            'rtms_unblinded' => $access->allowsScope($request->user(), $study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED),
            'imp_supply' => $access->allowsScope($request->user(), $study, 'imp_accountability', RegulatedAccessService::IMP_SUPPLY),
            'mdr' => $access->allowsScope($request->user(), $study, 'mdr', RegulatedAccessService::MDR_VIGILANCE),
            'ivdr' => $access->allowsScope($request->user(), $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY),
            'manage' => $clinical->allowsStudy($request->user(), $study, 'study.manage'),
        ];

        return view('studies.regulated-workbench', [
            'study' => $study,
            'profile' => $profile,
            'permissions' => $permissions,
            'grants' => $permissions['manage'] ? RegulatedAccessGrant::query()->where('study_id', $study->id)->with('user')->latest()->get() : collect(),
            'memberships' => $permissions['manage'] ? StudyMembership::query()->where('study_id', $study->id)->where('is_active', true)->with(['user', 'site'])->get() : collect(),
            'safetyCases' => $permissions['pv'] ? RegulatedSafetyCase::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'reconciliations' => $permissions['pv'] ? PvReconciliation::query()->where('study_id', $study->id)->latest()->limit(50)->get() : collect(),
            'transmissions' => $permissions['e2b'] ? E2bTransmission::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'kits' => ($permissions['rtms'] || $permissions['rtms_unblinded']) ? RtmsKit::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'devices' => $permissions['mdr'] ? RegulatedDevice::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'deviceIncidents' => $permissions['mdr'] ? DeviceIncident::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'analyzers' => $permissions['ivdr'] ? RegulatedAnalyzer::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'specimens' => $permissions['ivdr'] ? RegulatedSpecimen::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
            'results' => $permissions['ivdr'] ? PerformanceResult::query()->where('study_id', $study->id)->latest()->limit(100)->get() : collect(),
        ]);
    }
}
