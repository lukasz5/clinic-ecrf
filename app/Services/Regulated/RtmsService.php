<?php

namespace App\Services\Regulated;

use App\Enums\StudyRole;
use App\Models\BlindBreakRequest;
use App\Models\EmergencyUnblindDisclosure;
use App\Models\EmergencyUnblindReview;
use App\Models\ImpAccountabilityEntry;
use App\Models\LoginMfaChallenge;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\RtmsScheduleSlot;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Auth\LoginMfaService;
use App\Services\Clinical\OperationalGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RtmsService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly OperationalGate $operationalGate,
        private readonly LoginMfaService $mfa,
        private readonly ImpSupplyService $supply,
        private readonly ImpAccountabilityLedger $accountability,
        private readonly ProfileBLegacyWorkflowGuard $legacyWorkflows,
    ) {}

    public function registerKit(Study $study, User $actor, array $data): RtmsKit
    {
        $site = isset($data['study_site_id']) ? StudySite::query()->where('study_id', $study->id)->findOrFail($data['study_site_id']) : null;
        $this->access->assertScope($actor, $study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED, $site);
        $supplyKeys = ['imp_batch_id', 'imp_shipment_id'];
        $providedSupplyKeys = array_filter($supplyKeys, fn (string $key): bool => isset($data[$key]));
        if ($providedSupplyKeys !== [] && count($providedSupplyKeys) !== count($supplyKeys)) {
            throw ValidationException::withMessages(['supply' => 'Powiązanie supply v2 wymaga jednocześnie partii i wysyłki.']);
        }

        return DB::transaction(function () use ($study, $actor, $data, $providedSupplyKeys): RtmsKit {
            $binding = $providedSupplyKeys === [] ? null : $this->supply->assertKitBinding($study, $actor, $data);
            $kit = RtmsKit::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
                'study_site_id' => $data['study_site_id'] ?? null, 'kit_code' => $data['kit_code'],
                'blinded_label' => $data['blinded_label'], 'treatment_arm' => $data['treatment_arm'],
                'imp_batch_id' => $binding ? $binding['batch']->id : null,
                'imp_shipment_id' => $binding ? $binding['shipment']->id : null,
                'supply_binding_sha256' => $binding ? $binding['binding_sha256'] : null,
                'lot_number' => $binding ? $binding['batch']->batch_number : ($data['lot_number'] ?? null),
                'expires_at' => $binding ? $binding['batch']->expires_at : ($data['expires_at'] ?? null),
                'status' => 'available',
            ]);
            $entry = $this->accountability->append(
                $kit, null, 'received', 1, 1, 'Initial controlled kit receipt', $actor,
            );
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'rtms.kit_registered', $kit, [
                'kit_code' => $kit->kit_code, 'blinded_label' => $kit->blinded_label,
                'site_id' => $kit->study_site_id, 'supply_bound' => $binding !== null,
                'supply_binding_sha256' => $kit->supply_binding_sha256,
                'accountability_event_sha256' => $entry->event_sha256,
            ], 'Treatment arm intentionally excluded from audit payload');

            return $kit;
        }, 3);
    }

    public function allocate(Subject $subject, User $actor, array $data): RtmsRandomization
    {
        $subject->loadMissing('study.tenant', 'site');
        $this->access->assertScope($actor, $subject->study, 'rtms', RegulatedAccessService::RTSM_BLINDED, $subject->site);
        $this->legacyWorkflows->assertWriteAllowed($subject->study, 'alokacji z zatwierdzonego, podpisanego schedule RTSM');
        $this->operationalGate->assertCaptureAllowed($subject);
        if (! $subject->allowsClinicalDataCollection()) {
            throw ValidationException::withMessages(['subject' => 'Wydanie zestawu wymaga aktywnego uczestnika z obowiązującą zgodą główną.']);
        }
        if ($subject->randomization_number !== null || RtmsRandomization::query()->where('subject_id', $subject->id)->exists()) {
            throw ValidationException::withMessages(['subject' => 'Uczestnik ma już kontrolowaną alokację zestawu.']);
        }

        return DB::transaction(function () use ($subject, $actor, $data): RtmsRandomization {
            $lockedSubject = Subject::query()->lockForUpdate()->findOrFail($subject->id);
            if ($lockedSubject->randomization_number !== null
                || RtmsRandomization::query()->where('subject_id', $lockedSubject->id)->exists()) {
                throw ValidationException::withMessages(['subject' => 'Uczestnik ma już kontrolowaną alokację zestawu.']);
            }
            $kit = RtmsKit::query()->where('study_id', $subject->study_id)
                ->where('status', 'available')
                ->whereNull('imp_batch_id')
                ->whereNull('imp_shipment_id')
                ->where('study_site_id', $lockedSubject->study_site_id)
                ->where(function ($query): void {
                    $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today());
                })
                ->orderBy('expires_at')->orderBy('id')->lockForUpdate()->first();
            if (! $kit) {
                throw ValidationException::withMessages(['kit' => 'Brak dostępnego, niewygasłego zestawu dla ośrodka.']);
            }
            $randomization = RtmsRandomization::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $subject->study_id, 'subject_id' => $subject->id,
                'study_site_id' => $lockedSubject->study_site_id,
                'kit_id' => $kit->id, 'randomization_number' => $data['allocation_reference'],
                'stratification' => $data['stratification'] ?? [], 'treatment_arm' => $kit->treatment_arm,
                'allocation_method' => 'fefo_dispensing_not_randomization',
                'status' => 'dispensed', 'randomized_at' => now(), 'randomized_by' => $actor->id,
            ]);
            $kit->update(['status' => 'dispensed']);
            $lockedSubject->update(['randomization_number' => $data['allocation_reference'], 'status' => 'randomized']);
            $entry = $this->accountability->append(
                $kit, $lockedSubject, 'dispensed', -1, 0, $data['reason'], $actor,
            );
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'rtms.kit_allocated_fefo', $randomization, [
                'subject_key' => $subject->subject_key, 'allocation_reference' => $randomization->randomization_number,
                'kit_blinded_label' => $kit->blinded_label,
                'allocation_method' => $randomization->allocation_method,
                'accountability_event_sha256' => $entry->event_sha256,
            ], 'FEFO dispensing of a preconfigured kit; no randomization or minimization algorithm');

            return $randomization;
        }, 3);
    }

    public function recordAccountability(RtmsKit $kit, User $actor, array $data): ImpAccountabilityEntry
    {
        $study = Study::query()->findOrFail($kit->study_id);
        $site = $kit->study_site_id ? StudySite::query()->where('study_id', $study->id)->findOrFail($kit->study_site_id) : null;
        $this->access->assertScope($actor, $study, 'imp_accountability', RegulatedAccessService::IMP_SUPPLY, $site);

        return DB::transaction(function () use ($kit, $actor, $data, $study): ImpAccountabilityEntry {
            $locked = RtmsKit::query()->lockForUpdate()->findOrFail($kit->id);
            $last = ImpAccountabilityEntry::query()->where('kit_id', $locked->id)->latest('sequence')->first();
            $current = (float) ($last?->balance_after ?? 0);
            $quantity = (float) $data['quantity'];
            $subject = isset($data['subject_id'])
                ? Subject::query()->where('study_id', $study->id)->findOrFail($data['subject_id'])
                : null;
            $witness = isset($data['witnessed_by']) ? User::query()->findOrFail($data['witnessed_by']) : null;
            if ($witness?->id === $actor->id) {
                throw ValidationException::withMessages(['witnessed_by' => 'Świadek musi być inną osobą niż wykonujący operację.']);
            }
            if ($witness) {
                $site = $locked->study_site_id
                    ? StudySite::query()->where('study_id', $study->id)->findOrFail($locked->study_site_id)
                    : null;
                $this->access->assertScope($witness, $study, 'imp_accountability', RegulatedAccessService::IMP_SUPPLY, $site);
            }
            if ($locked->imp_batch_id !== null && in_array($data['action'], ['returned', 'destroyed'], true)
                && (! $witness || empty($data['witness_evidence_sha256']))) {
                throw ValidationException::withMessages(['witnessed_by' => 'Zwrot i zniszczenie IMP supply v2 wymagają niezależnego świadka oraz hasha dowodu.']);
            }
            if ($subject && $locked->study_site_id !== $subject->study_site_id) {
                throw ValidationException::withMessages(['subject_id' => 'Uczestnik i zestaw muszą należeć do tego samego ośrodka.']);
            }
            if (in_array($data['action'], ['received', 'dispensed'], true)) {
                throw ValidationException::withMessages(['action' => 'Odbiór i wydanie zapisują wyłącznie kontrolowane procesy rejestracji oraz alokacji FEFO.']);
            }
            if ($data['action'] === 'returned') {
                $allocation = RtmsRandomization::query()->where('kit_id', $locked->id)->first();
                if ($locked->status !== 'dispensed' || ! $subject || $allocation?->subject_id !== $subject->id || $quantity <= 0) {
                    throw ValidationException::withMessages(['action' => 'Zwrot wymaga dodatniej ilości, wydanego zestawu i zgodnego uczestnika.']);
                }
            }
            if ($data['action'] === 'destroyed'
                && (! in_array($locked->status, ['available', 'returned'], true) || $quantity >= 0)) {
                throw ValidationException::withMessages(['action' => 'Zniszczyć można dostępny lub zwrócony zestaw, zapisując ilość ujemną.']);
            }
            if ($data['action'] === 'reconciled' && abs($quantity) > 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Uzgodnienie salda jest zdarzeniem zerowym; korekta wymaga osobnej akcji correction.']);
            }
            if ($data['action'] === 'correction' && abs($quantity) < 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Korekta wymaga niezerowej różnicy i udokumentowanej przyczyny.']);
            }
            $balance = round($current + (float) $data['quantity'], 3);
            if ($balance < 0 || $balance > 1) {
                throw ValidationException::withMessages(['quantity' => 'Ledger pojedynczego zestawu musi pozostać w zakresie od 0 do 1.']);
            }
            if ($data['action'] === 'destroyed' && abs($balance) > 0.0001) {
                throw ValidationException::withMessages(['quantity' => 'Zniszczenie musi wyzerować saldo zestawu.']);
            }
            $entry = $this->accountability->append(
                $locked, $subject, $data['action'], $quantity, $balance, $data['reason'],
                $actor, $witness, $data['witness_evidence_sha256'] ?? null,
            );
            if ($data['action'] === 'returned') {
                $locked->update(['status' => 'returned']);
            } elseif ($data['action'] === 'destroyed') {
                $locked->update(['status' => 'destroyed']);
            }
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'imp.accountability_recorded', $entry, [
                'kit_code' => $locked->kit_code, 'action' => $entry->action,
                'quantity' => $entry->quantity, 'balance_after' => $entry->balance_after,
                'witnessed' => $entry->witnessed_by !== null, 'event_sha256' => $entry->event_sha256,
            ], 'Append-only IMP accountability entry');

            return $entry;
        }, 3);
    }

    public function requestBlindBreak(RtmsRandomization $randomization, User $actor, string $reason): BlindBreakRequest
    {
        $randomization->loadMissing('subject.study.tenant', 'subject.site');
        $this->access->assertScope($actor, $randomization->subject->study, 'rtms', RegulatedAccessService::RTSM_BLINDED, $randomization->subject->site);
        if ($randomization->status === 'unblinded'
            || BlindBreakRequest::query()->where('randomization_id', $randomization->id)->whereIn('status', ['pending', 'approved'])->exists()) {
            throw ValidationException::withMessages(['status' => 'Przydział jest już odślepiony albo ma aktywny wniosek.']);
        }
        $request = BlindBreakRequest::query()->create([
            'uuid' => (string) Str::uuid(), 'randomization_id' => $randomization->id,
            'reason' => $reason, 'status' => 'pending', 'requested_by' => $actor->id,
        ]);
        $this->audit->record($randomization->subject->study->tenant, $randomization->subject->study, $actor, 'rtms.blind_break_requested', $request, [
            'allocation_reference' => $randomization->randomization_number,
        ], 'Controlled blind break request for a preconfigured allocation');

        return $request;
    }

    /** @return array{mfa_required:bool,challenge_uuid:?string,expires_at:?string} */
    public function issueEmergencyUnblindChallenge(
        RtmsRandomization $randomization,
        User $actor,
        string $password,
        ?string $ip,
    ): array {
        $this->assertEmergencyInvestigator($randomization, $actor);
        $this->reauthenticate($actor, $password);

        if (! (bool) config('clinic.auth.mfa_required')) {
            return ['mfa_required' => false, 'challenge_uuid' => null, 'expires_at' => null];
        }

        $challenge = $this->mfa->issue($actor, $ip);
        $study = $randomization->subject->study;
        $this->audit->record($study->tenant, $study, $actor, 'rtms.emergency_unblind_step_up_issued', $randomization, [
            'allocation_reference' => $randomization->randomization_number,
            'challenge_uuid_sha256' => hash('sha256', $challenge->uuid),
            'expires_at' => $challenge->expires_at->toIso8601String(),
        ], 'Emergency unblinding MFA step-up challenge issued; no treatment disclosed');

        return [
            'mfa_required' => true,
            'challenge_uuid' => $challenge->uuid,
            'expires_at' => $challenge->expires_at->toIso8601String(),
        ];
    }

    /** @return array{allocation_reference:string,treatment_arm:string,disclosure:EmergencyUnblindDisclosure} */
    public function emergencyUnblind(
        RtmsRandomization $randomization,
        User $actor,
        array $data,
        ?string $ip,
    ): array {
        $this->assertEmergencyInvestigator($randomization, $actor);
        $this->reauthenticate($actor, $data['password']);
        $mfaRequired = (bool) config('clinic.auth.mfa_required');
        if ($mfaRequired) {
            $uuid = (string) ($data['mfa_challenge_uuid'] ?? '');
            $code = (string) ($data['mfa_code'] ?? '');
            if ($uuid === '' || $code === '') {
                throw ValidationException::withMessages(['mfa_code' => 'Awaryjne odślepienie wymaga aktualnego kodu MFA.']);
            }
            $belongsToActor = LoginMfaChallenge::query()
                ->where('uuid', $uuid)
                ->where('user_id', $actor->id)
                ->whereNull('consumed_at')
                ->exists();
            if (! $belongsToActor) {
                throw ValidationException::withMessages(['mfa_code' => 'Wyzwanie MFA nie należy do bieżącego badacza albo zostało zużyte.']);
            }
            $verified = $this->mfa->verify($uuid, $code, $ip);
            if ($verified->id !== $actor->id) {
                throw ValidationException::withMessages(['mfa_code' => 'Potwierdzenie MFA nie należy do bieżącego badacza.']);
            }
        }

        return DB::transaction(function () use ($randomization, $actor, $data, $mfaRequired): array {
            $locked = RtmsRandomization::query()->lockForUpdate()->findOrFail($randomization->id);
            $locked->loadMissing('subject.study.tenant', 'subject.site');
            if ($locked->status === 'unblinded'
                || EmergencyUnblindDisclosure::query()->where('randomization_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['status' => 'Przydział został już odślepiony.']);
            }
            $treatmentArm = $this->disclosureTreatment($locked);

            $disclosedAt = CarbonImmutable::now('UTC');
            $receipt = [
                'randomization_id' => $locked->id,
                'study_id' => $locked->study_id,
                'subject_id' => $locked->subject_id,
                'allocation_reference' => $locked->randomization_number,
                'disclosed_to' => $actor->id,
                'reason' => $data['reason'],
                'emergency_attested' => true,
                'reauthentication_method' => $mfaRequired ? 'password+mfa' : 'password',
                'mfa_verified' => $mfaRequired,
                'reauthenticated_at' => $disclosedAt->toIso8601String(),
                'disclosed_at' => $disclosedAt->toIso8601String(),
            ];
            $disclosure = EmergencyUnblindDisclosure::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $locked->study_id,
                'randomization_id' => $locked->id,
                'disclosed_to' => $actor->id,
                'reason' => $data['reason'],
                'emergency_attested' => true,
                'reauthentication_method' => $mfaRequired ? 'password+mfa' : 'password',
                'mfa_verified' => $mfaRequired,
                'reauthenticated_at' => $disclosedAt,
                'disclosed_at' => $disclosedAt,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($receipt)),
            ]);
            $locked->update(['status' => 'unblinded']);
            $this->audit->record($locked->subject->study->tenant, $locked->subject->study, $actor, 'rtms.emergency_unblind_disclosed', $disclosure, [
                'allocation_reference' => $locked->randomization_number,
                'disclosure_uuid' => $disclosure->uuid,
                'disclosure_sha256' => $disclosure->payload_sha256,
                'reauthentication_method' => $disclosure->reauthentication_method,
                'retrospective_review_status' => 'pending',
            ], 'Investigator emergency code break; treatment arm excluded from audit');

            return [
                'allocation_reference' => $locked->randomization_number,
                'treatment_arm' => $treatmentArm,
                'disclosure' => $disclosure,
            ];
        }, 3);
    }

    public function reviewEmergencyUnblind(
        EmergencyUnblindDisclosure $disclosure,
        User $actor,
        string $decision,
        string $notes,
    ): EmergencyUnblindReview {
        $disclosure->loadMissing('randomization.subject.study.tenant', 'randomization.subject.site');
        $study = $disclosure->randomization->subject->study;
        $this->access->assertScope($actor, $study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);
        if ($disclosure->disclosed_to === $actor->id) {
            throw ValidationException::withMessages(['review' => 'Przegląd musi wykonać inna osoba niż badacz odślepiający.']);
        }

        return DB::transaction(function () use ($disclosure, $actor, $decision, $notes, $study): EmergencyUnblindReview {
            $locked = EmergencyUnblindDisclosure::query()->lockForUpdate()->findOrFail($disclosure->id);
            if ($locked->review()->exists()) {
                throw ValidationException::withMessages(['review' => 'Awaryjne odślepienie zostało już retrospektywnie ocenione.']);
            }
            $reviewedAt = CarbonImmutable::now('UTC');
            $payload = [
                'disclosure_uuid' => $locked->uuid,
                'decision' => $decision,
                'notes' => $notes,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt->toIso8601String(),
            ];
            $review = EmergencyUnblindReview::query()->create([
                'uuid' => (string) Str::uuid(),
                'disclosure_id' => $locked->id,
                'decision' => $decision,
                'notes' => $notes,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt,
                'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'rtms.emergency_unblind_reviewed', $review, [
                'disclosure_uuid' => $locked->uuid,
                'decision' => $decision,
                'review_sha256' => $review->payload_sha256,
                'retrospective_review_status' => 'reviewed',
            ], 'Independent retrospective review of investigator emergency code break');

            return $review;
        }, 3);
    }

    public function approveBlindBreak(BlindBreakRequest $request, User $actor): array
    {
        $request->loadMissing('randomization.subject.study.tenant', 'randomization.subject.site');
        $study = $request->randomization->subject->study;
        $this->access->assertScope($actor, $study, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);

        return DB::transaction(function () use ($request, $actor, $study): array {
            $locked = BlindBreakRequest::query()->lockForUpdate()->findOrFail($request->id);
            $locked->loadMissing('randomization');
            $allocation = RtmsRandomization::query()->lockForUpdate()->findOrFail($locked->randomization_id);
            if ($locked->status !== 'pending' || $locked->requested_by === $actor->id || $allocation->status === 'unblinded') {
                throw ValidationException::withMessages(['approval' => 'Blind break wymaga otwartego wniosku, zaślepionego przydziału i niezależnego zatwierdzającego.']);
            }
            $treatmentArm = $this->disclosureTreatment($allocation);
            $now = CarbonImmutable::now('UTC');
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => $now, 'unblinded_at' => $now]);
            $allocation->update(['status' => 'unblinded']);
            $this->audit->record($study->tenant, $study, $actor, 'rtms.blind_break_approved', $locked, [
                'allocation_reference' => $allocation->randomization_number,
            ], 'Independent blind break approval; treatment arm excluded from audit');

            return ['allocation_reference' => $allocation->randomization_number, 'treatment_arm' => $treatmentArm];
        }, 3);
    }

    private function assertEmergencyInvestigator(RtmsRandomization $randomization, User $actor): StudyMembership
    {
        $randomization->loadMissing('subject.study.tenant', 'subject.site');
        $subject = $randomization->subject;
        $this->access->assertScope($actor, $subject->study, 'rtms', RegulatedAccessService::RTSM_BLINDED, $subject->site);
        $membership = StudyMembership::query()
            ->where('study_id', $subject->study_id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->where('role', StudyRole::Investigator->value)
            ->where(fn ($query) => $query->whereNull('study_site_id')->orWhere('study_site_id', $subject->study_site_id))
            ->get()
            ->first(fn (StudyMembership $candidate): bool => $candidate->hasCurrentTraining() && $candidate->hasCurrentAccessReview());
        abort_unless($membership, 403, 'Awaryjne odślepienie może wykonać wyłącznie bieżący, przeszkolony badacz uczestnika.');

        return $membership;
    }

    private function reauthenticate(User $actor, string $password): void
    {
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
        }
    }

    private function disclosureTreatment(RtmsRandomization $allocation): string
    {
        if ($allocation->rtms_schedule_slot_id === null) {
            return $allocation->treatment_arm;
        }

        $slot = RtmsScheduleSlot::query()->lockForUpdate()->findOrFail($allocation->rtms_schedule_slot_id);
        $row = [
            'sequence' => $slot->sequence,
            'stratum_code' => $slot->stratum_code,
            'allocation_code' => $slot->allocation_code,
            'treatment_arm' => $slot->treatment_arm,
        ];
        if ($slot->status !== 'consumed'
            || $slot->consumed_subject_id !== $allocation->subject_id
            || $slot->rtms_schedule_id !== $allocation->rtms_schedule_id
            || $slot->allocation_code !== $allocation->randomization_number
            || ! hash_equals($slot->row_sha256, hash('sha256', CanonicalJson::encode($row)))
            || ! hash_equals($slot->treatment_arm, $allocation->treatment_arm)) {
            throw ValidationException::withMessages(['allocation' => 'Nie można ujawnić leczenia: dowód skonsumowanego slotu RTSM jest niespójny.']);
        }

        return $slot->treatment_arm;
    }
}
