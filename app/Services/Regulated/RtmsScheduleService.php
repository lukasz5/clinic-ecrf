<?php

namespace App\Services\Regulated;

use App\Models\EligibilityAssessment;
use App\Models\RegulatedStudyProfile;
use App\Models\RtmsDesign;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\RtmsSchedule;
use App\Models\RtmsScheduleSlot;
use App\Models\Study;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ActiveStudyBuildGate;
use App\Services\Clinical\OperationalGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RtmsScheduleService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly ActiveStudyBuildGate $builds,
        private readonly OperationalGate $operationalGate,
        private readonly EvidenceSignatureVerifier $signatures,
        private readonly ImpAccountabilityLedger $accountability,
        private readonly AuditTrailService $audit,
    ) {}

    public function createDesign(Study $study, User $actor, array $data): RtmsDesign
    {
        $this->access->assertScope($actor, $study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);
        $profile = $this->activeProfile($study);
        $build = $this->builds->assertActive($study);
        $strata = collect($data['strata_codes'])->map(fn ($value) => trim((string) $value))->filter()->unique()->values()->all();
        if ($strata === []) {
            throw ValidationException::withMessages(['strata_codes' => 'Design musi definiować co najmniej jedną warstwę.']);
        }

        return DB::transaction(function () use ($study, $actor, $data, $profile, $build, $strata): RtmsDesign {
            $lockedStudy = Study::query()->with('tenant')->lockForUpdate()->findOrFail($study->id);
            if (RtmsDesign::query()->where('study_id', $study->id)->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['design' => 'Istnieje już draft designu RTSM.']);
            }
            $version = ((int) RtmsDesign::query()->where('study_id', $study->id)->max('version')) + 1;
            $definition = [
                'contract' => 'clinic-rtms-design.v2',
                'study_id' => $study->id,
                'version' => $version,
                'allocation_source' => 'externally_generated_signed_schedule',
                'autonomous_randomization' => false,
                'strata_codes' => $strata,
                'description' => $data['description'],
                'profile_id' => $profile->id,
                'profile_version' => $profile->version,
                'study_build_id' => $build?->id,
                'study_build_manifest_sha256' => $build?->manifest_sha256,
            ];
            $profileSnapshot = [
                'profile_id' => $profile->id,
                'profile_code' => $profile->profile_code,
                'version' => $profile->version,
                'features' => $profile->features,
            ];
            $design = RtmsDesign::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'regulated_profile_id' => $profile->id,
                'study_build_release_id' => $build?->id,
                'version' => $version,
                'status' => 'draft',
                'definition_payload' => $definition,
                'definition_sha256' => hash('sha256', CanonicalJson::encode($definition)),
                'profile_snapshot_sha256' => hash('sha256', CanonicalJson::encode($profileSnapshot)),
                'build_manifest_sha256' => $build?->manifest_sha256,
                'created_by' => $actor->id,
            ]);
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'rtms.design_drafted', $design, [
                'design_uuid' => $design->uuid,
                'version' => $version,
                'definition_sha256' => $design->definition_sha256,
                'autonomous_randomization' => false,
            ], 'Versioned RTSM design restricted to an externally generated signed schedule');

            return $design;
        }, 3);
    }

    public function approveDesign(RtmsDesign $design, User $actor): RtmsDesign
    {
        $design->loadMissing('study.tenant');
        $this->access->assertScope($actor, $design->study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);
        if ($design->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Design RTSM wymaga niezależnego zatwierdzającego.']);
        }

        return DB::transaction(function () use ($design, $actor): RtmsDesign {
            $designs = RtmsDesign::query()->where('study_id', $design->study_id)->lockForUpdate()->get();
            $locked = $designs->firstWhere('id', $design->id);
            if (! $locked || $locked->status !== 'draft' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Design nie oczekuje na niezależne zatwierdzenie.']);
            }
            $locked->loadMissing('study.tenant');
            $this->assertDesignSources($locked);
            $previous = $designs->firstWhere('status', 'active');
            if ($previous) {
                $previous->update(['status' => 'superseded', 'superseded_at' => now('UTC')]);
            }
            $locked->update(['status' => 'active', 'approved_by' => $actor->id, 'approved_at' => now('UTC')]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'rtms.design_activated', $locked, [
                'design_uuid' => $locked->uuid,
                'definition_sha256' => $locked->definition_sha256,
                'superseded_design_uuid' => $previous?->uuid,
            ], 'Independent activation of a versioned external-schedule RTSM design');

            return $locked->fresh();
        }, 3);
    }

    public function importSchedule(RtmsDesign $design, User $actor, array $data): RtmsSchedule
    {
        $design->loadMissing('study.tenant');
        $this->access->assertScope($actor, $design->study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);
        $this->assertDesignSources($design);
        if ($design->status !== 'active' || $design->schedule()->exists()) {
            throw ValidationException::withMessages(['schedule' => 'Schedule można zaimportować raz dla aktywnego designu.']);
        }
        $rows = $this->normalizedRows($design, $data['rows']);
        $document = $this->scheduleDocument($design, $rows);
        $hash = hash('sha256', CanonicalJson::encode($document));
        if (! hash_equals(strtolower($data['schedule_sha256']), $hash)) {
            throw ValidationException::withMessages(['schedule_sha256' => 'Hash schedule nie odpowiada canonical source snapshotowi.']);
        }
        $this->signatures->verify(
            'clinic-rtms-schedule.v1',
            $design->definition_sha256,
            $hash,
            $data['signing_key_id'],
            $data['detached_signature'],
        );

        return DB::transaction(function () use ($design, $actor, $data, $rows, $hash): RtmsSchedule {
            $locked = RtmsDesign::query()->lockForUpdate()->findOrFail($design->id);
            if ($locked->status !== 'active' || $locked->schedule()->exists()) {
                throw ValidationException::withMessages(['schedule' => 'Schedule został już zaimportowany albo design nie jest aktywny.']);
            }
            $schedule = RtmsSchedule::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $locked->study_id,
                'rtms_design_id' => $locked->id, 'source_name' => $data['source_name'],
                'statistician_identifier' => $data['statistician_identifier'],
                'signing_key_id' => $data['signing_key_id'], 'signature_algorithm' => 'ed25519',
                'detached_signature' => $data['detached_signature'], 'schedule_sha256' => $hash,
                'row_count' => count($rows), 'status' => 'imported', 'imported_by' => $actor->id,
            ]);
            foreach ($rows as $row) {
                RtmsScheduleSlot::query()->create([
                    'uuid' => (string) Str::uuid(), 'study_id' => $locked->study_id,
                    'rtms_schedule_id' => $schedule->id, 'sequence' => $row['sequence'],
                    'stratum_code' => $row['stratum_code'], 'allocation_code' => $row['allocation_code'],
                    'treatment_arm' => $row['treatment_arm'],
                    'row_sha256' => hash('sha256', CanonicalJson::encode($row)), 'status' => 'available',
                ]);
            }
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'rtms.schedule_imported', $schedule, [
                'design_uuid' => $locked->uuid, 'schedule_uuid' => $schedule->uuid,
                'schedule_sha256' => $hash, 'row_count' => count($rows),
                'signature_algorithm' => 'ed25519', 'signing_key_id' => $data['signing_key_id'],
            ], 'Trusted Ed25519-signed statistician schedule imported without autonomous randomization');

            return $schedule;
        }, 3);
    }

    public function approveSchedule(RtmsSchedule $schedule, User $actor): RtmsSchedule
    {
        $schedule->loadMissing('design.study.tenant', 'slots');
        $this->access->assertScope($actor, $schedule->design->study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);
        if ($schedule->imported_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Schedule wymaga niezależnego zatwierdzającego.']);
        }
        $this->assertScheduleIntegrity($schedule);

        return DB::transaction(function () use ($schedule, $actor): RtmsSchedule {
            $locked = RtmsSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            if ($locked->status !== 'imported' || $locked->imported_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Schedule nie oczekuje na niezależne zatwierdzenie.']);
            }
            $locked->load('design.study.tenant', 'slots');
            $this->assertScheduleIntegrity($locked);
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now('UTC')]);
            $this->audit->record($locked->design->study->tenant, $locked->design->study, $actor, 'rtms.schedule_approved', $locked, [
                'schedule_uuid' => $locked->uuid, 'schedule_sha256' => $locked->schedule_sha256,
                'row_count' => $locked->row_count,
            ], 'Independent approval of the immutable signed allocation schedule');

            return $locked->fresh();
        }, 3);
    }

    public function allocate(Subject $subject, User $actor, array $data): RtmsRandomization
    {
        $subject->loadMissing('study.tenant', 'site');
        $this->access->assertScope($actor, $subject->study, 'rtms', RegulatedAccessService::RTSM_BLINDED, $subject->site);
        $this->operationalGate->assertCaptureAllowed($subject);
        if (! $subject->allowsClinicalDataCollection()) {
            throw ValidationException::withMessages(['subject' => 'Alokacja wymaga aktywnej obowiązującej zgody.']);
        }
        $eligibility = $subject->eligibilityAssessments()->latest('assessed_at')->latest('id')->first();
        if (! $eligibility?->eligible) {
            throw ValidationException::withMessages(['eligibility' => 'Alokacja wymaga najnowszej pozytywnej oceny kwalifikacji.']);
        }
        $design = RtmsDesign::query()->where('study_id', $subject->study_id)->where('status', 'active')->with('schedule')->first();
        if (! $design || $design->schedule?->status !== 'approved') {
            throw ValidationException::withMessages(['schedule' => 'Brak aktywnego designu i zatwierdzonego schedule RTSM.']);
        }
        $this->assertDesignSources($design);
        $allowedStrata = $design->definition_payload['strata_codes'] ?? [];
        if (! in_array($data['stratum_code'], $allowedStrata, true)) {
            throw ValidationException::withMessages(['stratum_code' => 'Warstwa nie należy do aktywnego designu.']);
        }
        $witness = User::query()->findOrFail($data['witnessed_by']);
        if ($witness->id === $actor->id) {
            throw ValidationException::withMessages(['witnessed_by' => 'Wydanie wymaga odrębnego świadka.']);
        }
        $this->access->assertScope($witness, $subject->study, 'rtms', RegulatedAccessService::RTSM_BLINDED, $subject->site);

        return DB::transaction(function () use ($subject, $actor, $data, $design, $witness): RtmsRandomization {
            $lockedSubject = Subject::query()->with(['study.tenant', 'site'])->lockForUpdate()->findOrFail($subject->id);
            $this->operationalGate->assertCaptureAllowed($lockedSubject);
            if (! $lockedSubject->allowsClinicalDataCollection()) {
                throw ValidationException::withMessages(['subject' => 'Alokacja wymaga aktywnej obowiązującej zgody.']);
            }
            if ($lockedSubject->randomization_number !== null || RtmsRandomization::query()->where('subject_id', $lockedSubject->id)->exists()) {
                throw ValidationException::withMessages(['subject' => 'Uczestnik ma już alokację.']);
            }
            $eligibility = EligibilityAssessment::query()
                ->where('subject_id', $lockedSubject->id)
                ->latest('assessed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if (! $eligibility?->eligible) {
                throw ValidationException::withMessages(['eligibility' => 'Alokacja wymaga najnowszej pozytywnej oceny kwalifikacji.']);
            }
            $lockedDesign = RtmsDesign::query()
                ->where('study_id', $lockedSubject->study_id)
                ->whereKey($design->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if (! $lockedDesign) {
                throw ValidationException::withMessages(['design' => 'Design RTSM nie jest już aktywny.']);
            }
            $this->assertDesignSources($lockedDesign);
            $schedule = RtmsSchedule::query()->where('rtms_design_id', $lockedDesign->id)->where('status', 'approved')->lockForUpdate()->firstOrFail();
            $slot = RtmsScheduleSlot::query()
                ->where('rtms_schedule_id', $schedule->id)
                ->where('stratum_code', $data['stratum_code'])
                ->where('status', 'available')
                ->orderBy('sequence')
                ->lockForUpdate()
                ->first();
            if (! $slot) {
                throw ValidationException::withMessages(['schedule' => 'Brak wolnego slotu w wybranej warstwie.']);
            }
            $this->assertSlotIntegrity($slot);
            $kits = RtmsKit::query()
                ->where('study_id', $lockedSubject->study_id)
                ->where('study_site_id', $lockedSubject->study_site_id)
                ->where('status', 'available')
                ->whereNotNull('imp_batch_id')
                ->whereNotNull('imp_shipment_id')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()))
                ->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get();
            $kit = $kits->first(function (RtmsKit $candidate) use ($slot): bool {
                $candidate->loadMissing('batch.product', 'shipment');

                return $candidate->batch?->qp_status === 'released'
                    && in_array($candidate->shipment?->status, ['received', 'released'], true)
                    && $candidate->treatment_arm === $slot->treatment_arm
                    && $candidate->batch->product->treatment_arm === $slot->treatment_arm;
            });
            if (! $kit) {
                throw ValidationException::withMessages(['kit' => 'Brak zwolnionego, niekwarantannowego zestawu zgodnego z przypisanym slotem.']);
            }
            $eligibilitySnapshot = [
                'uuid' => $eligibility->uuid, 'criteria_version' => $eligibility->criteria_version,
                'eligible' => $eligibility->eligible, 'responses' => $eligibility->responses,
                'assessed_by' => $eligibility->assessed_by, 'assessed_at' => $eligibility->assessed_at->toIso8601String(),
            ];
            $randomizedAt = CarbonImmutable::now('UTC');
            $allocation = RtmsRandomization::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $lockedSubject->study_id,
                'subject_id' => $lockedSubject->id, 'study_site_id' => $lockedSubject->study_site_id,
                'kit_id' => $kit->id, 'rtms_design_id' => $lockedDesign->id, 'rtms_schedule_id' => $schedule->id,
                'rtms_schedule_slot_id' => $slot->id, 'eligibility_assessment_id' => $eligibility->id,
                'stratum_code' => $slot->stratum_code,
                'eligibility_snapshot_sha256' => hash('sha256', CanonicalJson::encode($eligibilitySnapshot)),
                'randomization_number' => $slot->allocation_code,
                'stratification' => ['stratum_code' => $slot->stratum_code],
                'treatment_arm' => $slot->treatment_arm,
                'allocation_method' => 'external_signed_schedule', 'status' => 'dispensed',
                'randomized_at' => $randomizedAt, 'randomized_by' => $actor->id,
            ]);
            $slot->update([
                'status' => 'consumed', 'consumed_subject_id' => $lockedSubject->id,
                'consumed_by' => $actor->id, 'consumed_at' => $randomizedAt,
            ]);
            $kit->update(['status' => 'dispensed']);
            $lockedSubject->update(['randomization_number' => $slot->allocation_code, 'status' => 'randomized']);
            $entry = $this->accountability->append(
                $kit, $lockedSubject, 'dispensed', -1, 0, $data['reason'], $actor,
                $witness, $data['witness_evidence_sha256'],
            );
            $subject->study->loadMissing('tenant');
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'rtms.signed_schedule_slot_consumed', $allocation, [
                'subject_key' => $lockedSubject->subject_key,
                'allocation_reference' => $slot->allocation_code,
                'schedule_sha256' => $schedule->schedule_sha256,
                'slot_row_sha256' => $slot->row_sha256,
                'stratum_code' => $slot->stratum_code,
                'kit_blinded_label' => $kit->blinded_label,
                'accountability_event_sha256' => $entry->event_sha256,
                'autonomous_randomization' => false,
            ], 'Atomic consumption of a pre-generated signed schedule slot; treatment arm excluded');

            return $allocation;
        }, 3);
    }

    private function activeProfile(Study $study): RegulatedStudyProfile
    {
        $profile = RegulatedStudyProfile::query()->where('study_id', $study->id)->where('status', 'active')->latest('version')->first();
        if (! $profile || ($profile->features['rtms'] ?? false) !== true) {
            throw ValidationException::withMessages(['regulated_profile' => 'Aktywny profil nie obejmuje RTSM.']);
        }

        return $profile;
    }

    private function assertDesignSources(RtmsDesign $design): void
    {
        $study = Study::query()->findOrFail($design->study_id);
        $profile = $this->activeProfile($study);
        $build = $this->builds->assertActive($study);
        $profileSnapshot = [
            'profile_id' => $profile->id, 'profile_code' => $profile->profile_code,
            'version' => $profile->version, 'features' => $profile->features,
        ];
        if ($profile->id !== $design->regulated_profile_id
            || ! hash_equals($design->profile_snapshot_sha256, hash('sha256', CanonicalJson::encode($profileSnapshot)))
            || $design->study_build_release_id !== $build?->id
            || $design->build_manifest_sha256 !== $build?->manifest_sha256
            || ! hash_equals($design->definition_sha256, hash('sha256', CanonicalJson::encode($design->definition_payload)))) {
            throw ValidationException::withMessages(['design' => 'Design nie odpowiada aktywnemu profilowi lub study build.']);
        }
    }

    private function normalizedRows(RtmsDesign $design, array $rows): array
    {
        $allowed = $design->definition_payload['strata_codes'] ?? [];
        $normalized = collect($rows)->map(fn (array $row): array => [
            'sequence' => (int) $row['sequence'],
            'stratum_code' => trim((string) $row['stratum_code']),
            'allocation_code' => trim((string) $row['allocation_code']),
            'treatment_arm' => trim((string) $row['treatment_arm']),
        ])->sortBy('sequence')->values();
        if ($normalized->pluck('sequence')->duplicates()->isNotEmpty()
            || $normalized->pluck('allocation_code')->duplicates()->isNotEmpty()
            || $normalized->contains(fn (array $row): bool => $row['sequence'] < 1
                || $row['allocation_code'] === '' || $row['treatment_arm'] === ''
                || ! in_array($row['stratum_code'], $allowed, true))) {
            throw ValidationException::withMessages(['rows' => 'Schedule zawiera duplikaty lub wartości spoza zatwierdzonego designu.']);
        }

        return $normalized->all();
    }

    private function scheduleDocument(RtmsDesign $design, array $rows): array
    {
        return [
            'contract' => 'clinic-rtms-schedule.v1', 'study_id' => $design->study_id,
            'design_uuid' => $design->uuid, 'design_sha256' => $design->definition_sha256,
            'rows' => $rows,
        ];
    }

    private function assertScheduleIntegrity(RtmsSchedule $schedule): void
    {
        $rows = $schedule->slots->sortBy('sequence')->map(fn (RtmsScheduleSlot $slot): array => [
            'sequence' => $slot->sequence, 'stratum_code' => $slot->stratum_code,
            'allocation_code' => $slot->allocation_code, 'treatment_arm' => $slot->treatment_arm,
        ])->values()->all();
        foreach ($schedule->slots as $slot) {
            $this->assertSlotIntegrity($slot);
        }
        $hash = hash('sha256', CanonicalJson::encode($this->scheduleDocument($schedule->design, $rows)));
        if ($schedule->row_count !== count($rows) || ! hash_equals($schedule->schedule_sha256, $hash)) {
            throw ValidationException::withMessages(['schedule' => 'Integralność schedule lub liczba wierszy jest nieprawidłowa.']);
        }
        $this->signatures->verify(
            'clinic-rtms-schedule.v1', $schedule->design->definition_sha256,
            $schedule->schedule_sha256, $schedule->signing_key_id, $schedule->detached_signature,
        );
    }

    private function assertSlotIntegrity(RtmsScheduleSlot $slot): void
    {
        $row = [
            'sequence' => $slot->sequence, 'stratum_code' => $slot->stratum_code,
            'allocation_code' => $slot->allocation_code, 'treatment_arm' => $slot->treatment_arm,
        ];
        if (! hash_equals($slot->row_sha256, hash('sha256', CanonicalJson::encode($row)))) {
            throw ValidationException::withMessages(['schedule' => 'Integralność slotu schedule jest naruszona.']);
        }
    }
}
