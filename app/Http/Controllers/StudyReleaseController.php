<?php

namespace App\Http\Controllers;

use App\Enums\StudyRole;
use App\Enums\StudyStatus;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\ClinicalAccessService;
use App\Support\ClinicalLabels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudyReleaseController extends Controller
{
    public const CHECKLIST = [
        'protocol_approved',
        'ethics_regulatory_ready',
        'metadata_approved',
        'access_and_training_ready',
        'privacy_and_security_ready',
    ];

    public function store(
        Request $request,
        Study $study,
        ClinicalAccessService $access,
        AuditTrailService $audit,
        ActiveStudyBuildGate $buildGate,
    ): RedirectResponse {
        $access->assertStudy($request->user(), $study, 'study.manage');
        $rules = [
            'target_status' => ['required', Rule::in([StudyStatus::Recruiting->value, StudyStatus::Active->value])],
        ];
        foreach (self::CHECKLIST as $item) {
            $rules["checklist.$item"] = ['required', 'accepted'];
        }
        $data = $request->validate($rules);

        DB::transaction(function () use ($study, $data, $request, $audit, $buildGate): void {
            $locked = Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('tenant');
            $activeBuild = $buildGate->assertActive($locked);
            $target = StudyStatus::from($data['target_status']);
            $firstRelease = $locked->released_at === null;

            if ($firstRelease && ! in_array($locked->status, [StudyStatus::Draft, StudyStatus::Startup], true)) {
                throw ValidationException::withMessages(['target_status' => 'Badanie można uruchomić wyłącznie na etapie wersji roboczej lub przygotowania.']);
            }
            if (! $firstRelease && ! ($locked->status === StudyStatus::Recruiting && $target === StudyStatus::Active)) {
                throw ValidationException::withMessages(['target_status' => 'Po uruchomieniu można przejść wyłącznie z rekrutacji do aktywnego badania.']);
            }
            if (! $locked->forms()->where('status', 'published')->exists()) {
                throw ValidationException::withMessages(['release' => 'Uruchomienie wymaga co najmniej jednej opublikowanej wersji eCRF.']);
            }
            if (! $locked->consentDocuments()->where('consent_type', 'main_icf')->where('status', 'approved')->exists()) {
                throw ValidationException::withMessages(['release' => 'Uruchomienie wymaga zatwierdzonej wersji głównego dokumentu świadomej zgody.']);
            }
            if (! $locked->visitTemplates()->where('active', true)->exists()) {
                throw ValidationException::withMessages(['release' => 'Uruchomienie wymaga aktywnego harmonogramu wizyt powiązanego z eCRF.']);
            }

            $releaseOwnerReady = StudyMembership::query()
                ->where('study_id', $locked->id)
                ->whereNull('study_site_id')
                ->where('is_active', true)
                ->whereIn('role', [StudyRole::SponsorAdmin->value, StudyRole::DataManager->value])
                ->get()
                ->contains(fn (StudyMembership $membership): bool => $membership->hasCurrentTraining());
            if (! $releaseOwnerReady) {
                throw ValidationException::withMessages(['release' => 'Uruchomienie wymaga przeszkolonego administratora sponsora lub menedżera danych z zakresem całego badania.']);
            }

            $before = $locked->status->value;
            $checklist = collect(self::CHECKLIST)->mapWithKeys(fn (string $key): array => [$key => true])->all();
            $locked->update([
                'status' => $target,
                'release_checklist' => $checklist,
                'released_at' => $locked->released_at ?? now(),
                'released_by' => $locked->released_by ?? $request->user()->id,
            ]);
            $audit->record($locked->tenant, $locked, $request->user(), 'study.operationally_released', $locked, [
                'status_before' => $before,
                'status_after' => $target->value,
                'checklist' => $checklist,
                'released_at' => $locked->released_at?->toIso8601String(),
                'study_build_uuid' => $activeBuild?->uuid,
                'study_build_manifest_sha256' => $activeBuild?->manifest_sha256,
            ], $firstRelease ? 'Controlled study release checklist completed' : 'Controlled promotion to active', $request);
        }, 3);

        return back()->with('status', 'Badanie zostało uruchomione. Nowy etap: '.ClinicalLabels::status($data['target_status']).'.');
    }
}
