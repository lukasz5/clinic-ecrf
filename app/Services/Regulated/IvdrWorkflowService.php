<?php

namespace App\Services\Regulated;

use App\Models\PerformanceResult;
use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabQcDecision;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedSpecimen;
use App\Models\RegulatedSpecimenVolumeEvent;
use App\Models\SpecimenCustodyEvent;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\OperationalGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IvdrWorkflowService
{
    private const CUSTODY_TRANSITIONS = [
        'collected' => ['received', 'shipped', 'rejected'],
        'received' => ['aliquoted', 'in_analysis', 'stored', 'rejected'],
        'shipped' => ['received', 'lost', 'rejected'],
        'aliquoted' => ['in_analysis', 'stored'],
        'in_analysis' => ['analyzed', 'invalid', 'stored'],
        'analyzed' => ['stored', 'destroyed'],
        'invalid' => ['stored', 'destroyed'],
        'stored' => ['in_analysis', 'shipped', 'destroyed'],
        'rejected' => ['destroyed'],
        'lost' => [],
        'destroyed' => [],
    ];

    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly OperationalGate $operationalGate,
        private readonly RegulatedExecutionGate $executionGate,
    ) {}

    public function registerAnalyzer(Study $study, User $actor, array $data): RegulatedAnalyzer
    {
        $site = isset($data['study_site_id']) ? StudySite::query()->where('study_id', $study->id)->findOrFail($data['study_site_id']) : null;
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $site);
        $analyzer = RegulatedAnalyzer::query()->create([...$data, 'uuid' => (string) Str::uuid(), 'study_id' => $study->id]);
        $study->loadMissing('tenant');
        $this->audit->record($study->tenant, $study, $actor, 'ivdr.analyzer_registered', $analyzer, [
            'analyzer_identifier' => $analyzer->analyzer_identifier, 'model' => $analyzer->model,
            'software_version' => $analyzer->software_version, 'calibration_evidence_sha256' => $analyzer->calibration_evidence_sha256,
        ], 'LIS/analyzer provenance registry');

        return $analyzer;
    }

    public function collectSpecimen(Subject $subject, User $actor, array $data): RegulatedSpecimen
    {
        $subject->loadMissing('study.tenant', 'site');
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $this->operationalGate->assertCaptureAllowed($subject);
        $release = $this->executionGate->active($subject->study, 'psp');
        if (! $subject->allowsClinicalDataCollection()) {
            throw ValidationException::withMessages([
                'subject' => 'Pobranie próbki wymaga aktywnego uczestnika, obowiązującej zgody i zamkniętego re-consent.',
            ]);
        }

        return DB::transaction(function () use ($subject, $actor, $data, $release): RegulatedSpecimen {
            $specimen = RegulatedSpecimen::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $subject->study_id, 'subject_id' => $subject->id,
                'study_site_id' => $subject->study_site_id,
                'execution_release_id' => $release->id,
                'accession_number' => $data['accession_number'], 'specimen_type' => $data['specimen_type'],
                'container_type' => $data['container_type'] ?? null, 'additive' => $data['additive'] ?? null,
                'initial_volume' => $data['initial_volume'], 'volume_balance' => $data['initial_volume'],
                'volume_unit' => $data['volume_unit'], 'volume_sequence' => 0,
                'collected_at' => $data['collected_at'], 'status' => 'collected',
                'custody_hash' => str_repeat('0', 64), 'created_by' => $actor->id,
            ]);
            $event = $this->appendCustodyEvent($specimen, $release->id, $actor, [
                'event_type' => 'collected', 'from_location' => null, 'to_location' => $data['location'],
                'custodian' => $data['custodian'], 'temperature_c' => $data['temperature_c'] ?? null,
                'occurred_at' => $data['collected_at'], 'notes' => $data['notes'] ?? null,
            ]);
            $volumeEvent = $this->appendVolumeEvent($specimen, $release->id, $actor, [
                'action' => 'initial', 'delta_volume' => $data['initial_volume'],
                'balance_after' => $data['initial_volume'], 'related_specimen_id' => null,
                'reason' => 'Initial collected specimen volume', 'occurred_at' => $data['collected_at'],
            ]);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.specimen_collected', $specimen, [
                'accession_number' => $specimen->accession_number, 'specimen_type' => $specimen->specimen_type,
                'custody_hash' => $event->event_hash, 'volume_hash' => $volumeEvent->event_hash,
                'execution_release_uuid' => $release->uuid,
            ], 'Chain-of-custody started');

            return $specimen->fresh();
        }, 3);
    }

    public function transfer(RegulatedSpecimen $specimen, User $actor, array $data): SpecimenCustodyEvent
    {
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($specimen->subject_id);
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $release = $this->executionGate->active($subject->study, 'psp');

        return DB::transaction(function () use ($specimen, $actor, $data, $subject, $release): SpecimenCustodyEvent {
            $locked = RegulatedSpecimen::query()->lockForUpdate()->findOrFail($specimen->id);
            $previous = SpecimenCustodyEvent::query()
                ->where('specimen_id', $locked->id)
                ->latest('id')
                ->lockForUpdate()
                ->firstOrFail();
            if (! in_array($data['event_type'], self::CUSTODY_TRANSITIONS[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages(['event_type' => "Niedozwolony etap chain-of-custody: {$locked->status} -> {$data['event_type']}."]);
            }
            if (! hash_equals(trim($previous->to_location), trim($data['from_location']))) {
                throw ValidationException::withMessages(['from_location' => 'Lokalizacja źródłowa musi odpowiadać ostatniej potwierdzonej lokalizacji próbki.']);
            }
            $occurredAt = CarbonImmutable::parse($data['occurred_at'])->utc();
            if ($occurredAt->lt($previous->occurred_at) || $occurredAt->lt($locked->collected_at)) {
                throw ValidationException::withMessages(['occurred_at' => 'Czas zdarzeń chain-of-custody musi być monotoniczny.']);
            }
            $event = $this->appendCustodyEvent($locked, $release->id, $actor, $data, $previous);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.specimen_transferred', $event, [
                'accession_number' => $locked->accession_number, 'event_type' => $event->event_type,
                'event_hash' => $event->event_hash, 'previous_hash' => $event->previous_hash,
            ], 'Append-only specimen custody transition');

            return $event;
        }, 3);
    }

    public function aliquot(RegulatedSpecimen $parent, User $actor, array $data): RegulatedSpecimen
    {
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($parent->subject_id);
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $this->operationalGate->assertCaptureAllowed($subject);
        $release = $this->executionGate->active($subject->study, 'psp');

        return DB::transaction(function () use ($parent, $actor, $data, $subject, $release): RegulatedSpecimen {
            $locked = RegulatedSpecimen::query()->lockForUpdate()->findOrFail($parent->id);
            if (in_array($locked->status, ['rejected', 'lost', 'destroyed'], true)) {
                throw ValidationException::withMessages(['specimen' => 'Z tego stanu próbki nie można utworzyć aliquotu.']);
            }
            if ($locked->volume_unit === null || $locked->volume_balance === null || $locked->volume_unit !== $data['volume_unit']) {
                throw ValidationException::withMessages(['volume_unit' => 'Jednostka objętości musi odpowiadać próbce źródłowej.']);
            }
            $amount = round((float) $data['volume'], 4);
            $balance = round((float) $locked->volume_balance, 4);
            if ($amount <= 0 || $amount > $balance) {
                throw ValidationException::withMessages(['volume' => 'Objętość aliquotu musi być dodatnia i nie może przekraczać bilansu próbki.']);
            }
            $previousCustody = $locked->custodyEvents()->latest('id')->lockForUpdate()->firstOrFail();
            $previousVolume = $locked->volumeEvents()->latest('sequence')->lockForUpdate()->firstOrFail();
            $child = RegulatedSpecimen::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $locked->study_id, 'subject_id' => $locked->subject_id,
                'study_site_id' => $locked->study_site_id, 'parent_specimen_id' => $locked->id,
                'execution_release_id' => $release->id,
                'accession_number' => $data['accession_number'], 'specimen_type' => $locked->specimen_type,
                'container_type' => $data['container_type'] ?? $locked->container_type,
                'additive' => $data['additive'] ?? $locked->additive,
                'initial_volume' => $amount, 'volume_balance' => $amount, 'volume_unit' => $locked->volume_unit,
                'collected_at' => $locked->collected_at, 'status' => 'aliquoted',
                'custody_hash' => str_repeat('0', 64), 'volume_sequence' => 0, 'created_by' => $actor->id,
            ]);
            $custody = $this->appendCustodyEvent($child, $release->id, $actor, [
                'event_type' => 'aliquoted', 'from_location' => $previousCustody->to_location,
                'to_location' => $data['location'], 'custodian' => $data['custodian'],
                'temperature_c' => $data['temperature_c'] ?? null, 'occurred_at' => $data['aliquoted_at'],
                'notes' => $data['reason'],
            ]);
            $childVolume = $this->appendVolumeEvent($child, $release->id, $actor, [
                'action' => 'aliquot_in', 'delta_volume' => $amount, 'balance_after' => $amount,
                'related_specimen_id' => $locked->id, 'reason' => $data['reason'],
                'occurred_at' => $data['aliquoted_at'],
            ]);
            $parentVolume = $this->appendVolumeEvent($locked, $release->id, $actor, [
                'action' => 'aliquot_out', 'delta_volume' => -$amount, 'balance_after' => round($balance - $amount, 4),
                'related_specimen_id' => $child->id, 'reason' => $data['reason'],
                'occurred_at' => $data['aliquoted_at'],
            ], $previousVolume);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.specimen_aliquoted', $child, [
                'parent_uuid' => $locked->uuid, 'child_uuid' => $child->uuid,
                'parent_volume_hash' => $parentVolume->event_hash, 'child_volume_hash' => $childVolume->event_hash,
                'custody_hash' => $custody->event_hash, 'execution_release_uuid' => $release->uuid,
            ], $data['reason']);

            return $child->fresh();
        }, 3);
    }

    public function recordPerformanceResult(
        RegulatedSpecimen $specimen,
        RegulatedLabRun $run,
        RegulatedIvdrResultSource $source,
        User $actor,
        array $data,
    ): PerformanceResult {
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($specimen->subject_id);
        $run->loadMissing(['analyzer', 'assay.endpoint', 'qcDecisions']);
        $analyzer = $run->analyzer;
        if ($run->study_id !== $specimen->study_id || $run->specimen_id !== $specimen->id
            || $run->study_site_id !== $specimen->study_site_id || $analyzer?->study_id !== $specimen->study_id) {
            abort(404);
        }
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $release = $this->executionGate->active($subject->study, 'psp');
        if ($run->execution_release_id !== $release->id || $run->status !== 'accepted') {
            throw ValidationException::withMessages(['lab_run_id' => 'Wynik wymaga accepted QC run z aktywnego execution release.']);
        }
        if ($source->study_id !== $run->study_id || $source->study_site_id !== $run->study_site_id
            || $source->execution_release_id !== $release->id || $source->lab_run_id !== $run->id
            || $source->specimen_id !== $specimen->id || $source->status !== 'approved'
            || $source->reviewed_by === null || $source->reviewed_by === $source->staged_by) {
            throw ValidationException::withMessages(['result_source_id' => 'Wynik wymaga niezależnie zatwierdzonego źródła z tego runu i aktywnego execution release.']);
        }
        $decision = $run->qcDecisions->sortByDesc('version')->first();
        if (! $decision instanceof RegulatedLabQcDecision || ! in_array($decision->decision, ['accepted', 'override_accepted'], true)) {
            throw ValidationException::withMessages(['qc' => 'Run nie posiada końcowej, zaakceptowanej decyzji QC.']);
        }
        if (! in_array($specimen->status, ['in_analysis', 'analyzed'], true)) {
            throw ValidationException::withMessages(['specimen' => 'Wynik można zapisać tylko dla próbki w analizie lub po analizie.']);
        }
        if ($analyzer->status !== 'qualified' || $analyzer->last_calibrated_at === null
            || $analyzer->last_calibrated_at->gt(CarbonImmutable::parse($data['measured_at']))) {
            throw ValidationException::withMessages(['analyzer' => 'Wynik wymaga zakwalifikowanego analizatora z kalibracją wykonaną przed pomiarem.']);
        }
        if ($data['validity'] === 'valid' && ($data['result_value'] ?? null) === null) {
            throw ValidationException::withMessages(['result_value' => 'Ważny wynik wymaga wartości.']);
        }
        if (in_array($data['validity'], ['invalid', 'indeterminate'], true) && empty($data['invalid_reason'])) {
            throw ValidationException::withMessages(['invalid_reason' => 'Wynik invalid/indeterminate wymaga przyczyny.']);
        }
        if (! hash_equals($data['source_payload_sha256'], hash('sha256', $data['source_payload']))) {
            throw ValidationException::withMessages(['source_payload_sha256' => 'Checksum źródłowego komunikatu LIS nie jest zgodny.']);
        }
        if (! hash_equals($source->source_payload_sha256, $data['source_payload_sha256'])) {
            throw ValidationException::withMessages(['source_payload_sha256' => 'Checksum wyniku musi odpowiadać zatwierdzonemu źródłu.']);
        }
        $measuredAt = CarbonImmutable::parse($data['measured_at'])->utc();
        if ($measuredAt->lt($run->started_at) || ($run->completed_at && $measuredAt->gt($run->completed_at))) {
            throw ValidationException::withMessages(['measured_at' => 'Czas pomiaru musi mieścić się w zaakceptowanym runie.']);
        }
        $endpoint = $run->assay?->endpoint;
        if (! $endpoint || $endpoint->plan_version_id !== $release->plan_version_id) {
            throw ValidationException::withMessages(['endpoint' => 'Assay nie wskazuje zatwierdzonego endpointu aktywnego PSP.']);
        }
        $unit = $run->assay->unit ?? $endpoint->unit;
        if (isset($data['unit']) && $unit !== null && $data['unit'] !== $unit) {
            throw ValidationException::withMessages(['unit' => 'Jednostka wyniku musi odpowiadać assay i endpointowi PSP.']);
        }
        if ($data['validity'] === 'valid' && (string) $source->proposed_value !== (string) $data['result_value']) {
            throw ValidationException::withMessages(['result_value' => 'Wartość ważnego wyniku musi odpowiadać niezależnie zatwierdzonemu źródłu.']);
        }
        if ($source->proposed_unit !== null && $unit !== null && $source->proposed_unit !== $unit) {
            throw ValidationException::withMessages(['unit' => 'Jednostka zatwierdzonego źródła nie odpowiada assay i endpointowi PSP.']);
        }

        $result = PerformanceResult::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $specimen->study_id, 'specimen_id' => $specimen->id,
            'study_site_id' => $subject->study_site_id,
            'execution_release_id' => $release->id, 'result_source_id' => $source->id,
            'lab_run_id' => $run->id, 'plan_endpoint_id' => $endpoint->id, 'qc_decision_id' => $decision->id,
            'analyzer_id' => $analyzer->id, 'endpoint_code' => $endpoint->endpoint_code,
            'replicate' => $data['replicate'] ?? 1, 'assay_name' => $run->assay->name,
            'result_value' => $data['result_value'] ?? null, 'unit' => $unit,
            'interpretation' => $data['interpretation'] ?? null, 'validity' => $data['validity'],
            'invalid_reason' => $data['invalid_reason'] ?? null, 'source_message_identifier' => $data['source_message_identifier'] ?? null,
            'source_payload_sha256' => $data['source_payload_sha256'], 'measured_at' => $data['measured_at'], 'recorded_by' => $actor->id,
        ]);
        $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.performance_result_recorded', $result, [
            'accession_number' => $specimen->accession_number, 'endpoint_code' => $result->endpoint_code,
            'validity' => $result->validity, 'analyzer_identifier' => $analyzer->analyzer_identifier,
            'software_version' => $analyzer->software_version, 'source_message_identifier' => $result->source_message_identifier,
            'source_payload_sha256' => $result->source_payload_sha256, 'lab_run_uuid' => $run->uuid,
            'qc_decision_uuid' => $decision->uuid, 'execution_release_uuid' => $release->uuid,
        ], 'IVDR performance endpoint with LIS/analyzer provenance; result value excluded');

        return $result;
    }

    public function verifyVolumeLedger(RegulatedSpecimen $specimen): bool
    {
        $previous = null;
        $lastBalance = null;
        foreach ($specimen->volumeEvents()->orderBy('sequence')->get() as $event) {
            $document = [
                'uuid' => $event->uuid, 'specimen_id' => $event->specimen_id,
                'related_specimen_id' => $event->related_specimen_id, 'sequence' => $event->sequence,
                'action' => $event->action,
                'delta_volume' => number_format((float) $event->delta_volume, 4, '.', ''),
                'balance_after' => number_format((float) $event->balance_after, 4, '.', ''),
                'volume_unit' => $event->volume_unit,
                'reason_sha256' => hash('sha256', (string) $event->reason),
                'occurred_at' => $event->occurred_at->utc()->toIso8601String(),
                'recorded_by' => $event->recorded_by, 'previous_hash' => $previous,
            ];
            $expected = hash('sha256', CanonicalJson::encode($document));
            if (! hash_equals($expected, $event->event_hash)
                || (($previous === null) !== ($event->previous_hash === null))
                || ($previous !== null && ! hash_equals($previous, (string) $event->previous_hash))) {
                return false;
            }
            $previous = $event->event_hash;
            $lastBalance = (float) $event->balance_after;
        }
        $fresh = $specimen->fresh();

        return $previous !== null
            && hash_equals($previous, (string) $fresh->volume_hash)
            && abs((float) $fresh->volume_balance - (float) $lastBalance) < 0.0001;
    }

    public function verifyCustody(RegulatedSpecimen $specimen): bool
    {
        $previous = null;
        foreach ($specimen->custodyEvents()->orderBy('id')->get() as $event) {
            $document = [
                'uuid' => $event->uuid, 'specimen_id' => $event->specimen_id,
                'event_type' => $event->event_type, 'from_location' => $event->from_location,
                'to_location' => $event->to_location, 'custodian' => $event->custodian,
                'temperature_c' => $event->temperature_c === null ? null : number_format((float) $event->temperature_c, 2, '.', ''),
                'occurred_at' => $event->occurred_at->utc()->toIso8601String(),
                'notes_sha256' => hash('sha256', (string) $event->notes),
                'recorded_by' => $event->recorded_by,
                'previous_hash' => $previous,
            ];
            $expected = hash('sha256', CanonicalJson::encode($document));
            $previousMatches = ($previous === null && $event->previous_hash === null)
                || ($previous !== null && $event->previous_hash !== null && hash_equals($previous, $event->previous_hash));
            if (! hash_equals($expected, $event->event_hash) || ! $previousMatches) {
                return false;
            }
            $previous = $event->event_hash;
        }

        return $previous !== null && hash_equals($previous, $specimen->fresh()->custody_hash);
    }

    private function appendCustodyEvent(
        RegulatedSpecimen $specimen,
        int $executionReleaseId,
        User $actor,
        array $data,
        ?SpecimenCustodyEvent $previous = null,
    ): SpecimenCustodyEvent {
        $uuid = (string) Str::uuid();
        $document = [
            'uuid' => $uuid, 'specimen_id' => $specimen->id, 'event_type' => $data['event_type'],
            'from_location' => $data['from_location'] ?? null, 'to_location' => $data['to_location'],
            'custodian' => $data['custodian'],
            'temperature_c' => isset($data['temperature_c']) ? number_format((float) $data['temperature_c'], 2, '.', '') : null,
            'occurred_at' => CarbonImmutable::parse($data['occurred_at'])->utc()->toIso8601String(),
            'notes_sha256' => hash('sha256', (string) ($data['notes'] ?? '')),
            'recorded_by' => $actor->id,
            'previous_hash' => $previous?->event_hash,
        ];
        $hash = hash('sha256', CanonicalJson::encode($document));
        $event = SpecimenCustodyEvent::query()->create([
            ...$document,
            'study_id' => $specimen->study_id,
            'study_site_id' => $specimen->study_site_id,
            'execution_release_id' => $executionReleaseId,
            'notes' => $data['notes'] ?? null,
            'event_hash' => $hash,
            'recorded_by' => $actor->id,
        ]);
        $specimen->update(['status' => $data['event_type'], 'custody_hash' => $hash]);

        return $event;
    }

    private function appendVolumeEvent(
        RegulatedSpecimen $specimen,
        int $executionReleaseId,
        User $actor,
        array $data,
        ?RegulatedSpecimenVolumeEvent $previous = null,
    ): RegulatedSpecimenVolumeEvent {
        $previous ??= $specimen->volumeEvents()->latest('sequence')->first();
        $uuid = (string) Str::uuid();
        $document = [
            'uuid' => $uuid, 'specimen_id' => $specimen->id,
            'related_specimen_id' => $data['related_specimen_id'] ?? null,
            'sequence' => ($previous?->sequence ?? 0) + 1, 'action' => $data['action'],
            'delta_volume' => number_format((float) $data['delta_volume'], 4, '.', ''),
            'balance_after' => number_format((float) $data['balance_after'], 4, '.', ''),
            'volume_unit' => $specimen->volume_unit,
            'reason_sha256' => hash('sha256', (string) ($data['reason'] ?? '')),
            'occurred_at' => CarbonImmutable::parse($data['occurred_at'])->utc()->toIso8601String(),
            'recorded_by' => $actor->id, 'previous_hash' => $previous?->event_hash,
        ];
        $event = RegulatedSpecimenVolumeEvent::query()->create([
            ...$document, 'study_id' => $specimen->study_id, 'study_site_id' => $specimen->study_site_id,
            'execution_release_id' => $executionReleaseId,
            'reason' => $data['reason'] ?? null, 'event_hash' => hash('sha256', CanonicalJson::encode($document)),
        ]);
        $specimen->update([
            'volume_balance' => $data['balance_after'],
            'volume_sequence' => $event->sequence,
            'volume_hash' => $event->event_hash,
        ]);

        return $event;
    }
}
