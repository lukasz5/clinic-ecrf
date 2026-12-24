<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\Enums\StudyRole;
use App\Enums\StudyStatus;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudySiteActivationController extends Controller
{
    public const CHECKLIST = [
        'local_approval_ready',
        'contract_and_budget_ready',
        'delegation_log_ready',
        'staff_training_ready',
        'facilities_ready',
    ];

    public function store(
        Request $request,
        StudySite $site,
        ClinicalAccessService $access,
        AuditTrailService $audit,
    ): RedirectResponse {
        $site->loadMissing('study.tenant');
        $access->assertStudy($request->user(), $site->study, 'study.manage');
        $rules = [
            'principal_investigator_id' => [
                'required', 'integer',
                Rule::exists('users', 'id')->where('tenant_id', $site->study->tenant_id)->where('status', 'active'),
            ],
        ];
        foreach (self::CHECKLIST as $item) {
            $rules["checklist.$item"] = ['required', 'accepted'];
        }
        $data = $request->validate($rules);

        DB::transaction(function () use ($site, $data, $request, $audit): void {
            $locked = StudySite::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('study.tenant');
            if ($locked->status !== SiteStatus::Startup || $locked->activated_at !== null) {
                throw ValidationException::withMessages(['site' => 'Aktywować można tylko ośrodek na etapie przygotowania.']);
            }
            if ($locked->study->released_at === null
                || ! in_array($locked->study->status, [StudyStatus::Recruiting, StudyStatus::Active], true)) {
                throw ValidationException::withMessages(['study' => 'Najpierw uruchom badanie na etapie rekrutacji lub aktywnego badania.']);
            }

            $investigator = User::query()
                ->whereKey($data['principal_investigator_id'])
                ->where('tenant_id', $locked->study->tenant_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();
            $trainedDelegation = StudyMembership::query()
                ->where('study_id', $locked->study_id)
                ->where('user_id', $investigator->id)
                ->where('role', StudyRole::Investigator->value)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('study_site_id')->orWhere('study_site_id', $locked->id))
                ->get()
                ->contains(fn (StudyMembership $membership): bool => $membership->hasCurrentTraining());
            if (! $trainedDelegation) {
                throw ValidationException::withMessages([
                    'principal_investigator_id' => 'Główny badacz musi mieć w tym ośrodku aktywną rolę badacza i aktualne szkolenie.',
                ]);
            }

            $checklist = collect(self::CHECKLIST)->mapWithKeys(fn (string $key): array => [$key => true])->all();
            $locked->update([
                'status' => SiteStatus::Active,
                'principal_investigator_id' => $investigator->id,
                'activation_checklist' => $checklist,
                'activated_at' => now(),
                'activated_by' => $request->user()->id,
            ]);
            $audit->record($locked->study->tenant, $locked->study, $request->user(), 'site.operationally_activated', $locked, [
                'site_code' => $locked->code,
                'principal_investigator_uuid' => $investigator->uuid,
                'checklist' => $checklist,
                'activated_at' => $locked->activated_at?->toIso8601String(),
            ], 'Controlled site activation checklist completed', $request);
        }, 3);

        return back()->with('status', 'Ośrodek został aktywowany operacyjnie.');
    }
}
