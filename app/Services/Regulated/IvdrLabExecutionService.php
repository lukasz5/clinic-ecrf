<?php

namespace App\Services\Regulated;

use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedAssay;
use App\Models\RegulatedLabQcDecision;
use App\Models\RegulatedLabQcResult;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedSpecimen;
use App\Models\Study;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\OperationalGate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IvdrLabExecutionService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly RegulatedExecutionGate $executionGate,
        private readonly AuditTrailService $audit,
        private readonly OperationalGate $operationalGate,
    ) {}

    public function registerAssay(
        Study $study,
        RegulatedPlanEndpoint $endpoint,
        User $actor,
        array $data,
        ?Request $request = null,
    ): RegulatedAssay {
        $this->access->assertScope($actor, $study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY);
        $release = $this->executionGate->active($study, 'psp');
        $endpoint = $this->executionGate->endpoint($release, $endpoint->id);
        if (! in_array($endpoint->endpoint_domain, ['analytical_performance', 'clinical_performance', 'safety'], true)) {
            throw ValidationException::withMessages(['plan_endpoint_id' => 'Assay wymaga endpointu PSP.']);
        }
        if ($endpoint->unit !== null && ($data['unit'] ?? null) !== $endpoint->unit) {
            throw ValidationException::withMessages(['unit' => 'Jednostka assay musi odpowiadać zatwierdzonemu endpointowi PSP.']);
        }
        $definition = [
            'assay_code' => $data['assay_code'],
            'name' => $data['name'],
            'version' => (int) $data['version'],
            'unit' => $data['unit'] ?? null,
            'reference_method' => $data['reference_method'] ?? null,
            'endpoint_sha256' => $endpoint->definition_sha256,
            'execution_release_sha256' => $release->manifest_sha256,
        ];

        return DB::transaction(function () use ($study, $endpoint, $actor, $data, $request, $release, $definition): RegulatedAssay {
            Study::query()->lockForUpdate()->findOrFail($study->id);
            $assay = RegulatedAssay::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'execution_release_id' => $release->id,
                'plan_version_id' => $release->plan_version_id,
                'plan_endpoint_id' => $endpoint->id,
                'assay_code' => $data['assay_code'],
                'name' => $data['name'],
                'version' => $data['version'],
                'unit' => $data['unit'] ?? null,
                'reference_method' => $data['reference_method'] ?? null,
                'definition_sha256' => hash('sha256', CanonicalJson::encode($definition)),
                'status' => 'active',
                'created_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'ivdr.assay_registered', $assay, [
                'assay_uuid' => $assay->uuid,
                'assay_code' => $assay->assay_code,
                'version' => $assay->version,
                'endpoint_uuid' => $endpoint->uuid,
                'execution_release_uuid' => $release->uuid,
                'definition_sha256' => $assay->definition_sha256,
            ], 'Versioned assay bound to approved PSP endpoint', $request);

            return $assay;
        }, 3);
    }

    public function startRun(
        RegulatedSpecimen $specimen,
        RegulatedAnalyzer $analyzer,
        RegulatedAssay $assay,
        User $actor,
        array $data,
        ?Request $request = null,
    ): RegulatedLabRun {
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($specimen->subject_id);
        $this->operationalGate->assertCaptureAllowed($subject);
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $release = $this->executionGate->active($subject->study, 'psp');
        if ($assay->study_id !== $specimen->study_id
            || $assay->execution_release_id !== $release->id
            || $analyzer->study_id !== $specimen->study_id
            || ($analyzer->study_site_id !== null && $analyzer->study_site_id !== $specimen->study_site_id)) {
            abort(404);
        }
        if (! in_array($specimen->status, ['received', 'aliquoted', 'in_analysis', 'stored'], true)) {
            throw ValidationException::withMessages(['specimen' => 'Stan próbki nie pozwala rozpocząć runu.']);
        }
        $startedAt = CarbonImmutable::parse($data['started_at'])->utc();
        if ($startedAt->lt($specimen->collected_at)) {
            throw ValidationException::withMessages(['started_at' => 'Run nie może rozpocząć się przed pobraniem próbki.']);
        }
        if ($analyzer->status !== 'qualified' || $analyzer->last_calibrated_at === null || $analyzer->last_calibrated_at->gt($startedAt)) {
            throw ValidationException::withMessages(['analyzer_id' => 'Run wymaga zakwalifikowanego analizatora skalibrowanego przed rozpoczęciem.']);
        }

        return DB::transaction(function () use ($specimen, $analyzer, $assay, $actor, $data, $request, $subject, $release, $startedAt): RegulatedLabRun {
            RegulatedSpecimen::query()->lockForUpdate()->findOrFail($specimen->id);
            $run = RegulatedLabRun::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $specimen->study_id,
                'study_site_id' => $specimen->study_site_id,
                'specimen_id' => $specimen->id,
                'analyzer_id' => $analyzer->id,
                'assay_id' => $assay->id,
                'execution_release_id' => $release->id,
                'run_number' => $data['run_number'],
                'reagent_lot' => $data['reagent_lot'] ?? null,
                'calibrator_lot' => $data['calibrator_lot'] ?? null,
                'control_lot' => $data['control_lot'] ?? null,
                'started_at' => $startedAt,
                'status' => 'open',
                'recorded_by' => $actor->id,
            ]);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.lab_run_started', $run, [
                'run_uuid' => $run->uuid,
                'run_number' => $run->run_number,
                'specimen_uuid' => $specimen->uuid,
                'assay_uuid' => $assay->uuid,
                'analyzer_identifier' => $analyzer->analyzer_identifier,
                'execution_release_uuid' => $release->uuid,
            ], 'Lab run opened under active PSP execution release', $request);

            return $run;
        }, 3);
    }

    public function addQcResult(RegulatedLabRun $run, User $actor, array $data, ?Request $request = null): RegulatedLabQcResult
    {
        $run->loadMissing('specimen');
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($run->specimen->subject_id);
        $this->operationalGate->assertCaptureAllowed($subject);
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $release = $this->executionGate->active($subject->study, 'psp');
        if ($release->id !== $run->execution_release_id) {
            throw ValidationException::withMessages(['execution_release' => 'Run nie należy do aktywnego execution release.']);
        }

        return DB::transaction(function () use ($run, $actor, $data, $request, $subject): RegulatedLabQcResult {
            $locked = RegulatedLabRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'QC można dopisywać wyłącznie do otwartego runu.']);
            }
            $min = (float) $data['expected_min'];
            $max = (float) $data['expected_max'];
            $observed = (float) $data['observed_value'];
            if ($min > $max) {
                throw ValidationException::withMessages(['expected_min' => 'Dolna granica QC nie może przekraczać górnej.']);
            }
            $qc = RegulatedLabQcResult::query()->create([
                'uuid' => (string) Str::uuid(),
                'lab_run_id' => $locked->id,
                'study_id' => $locked->study_id,
                'sequence' => ((int) $locked->qcResults()->max('sequence')) + 1,
                'control_name' => $data['control_name'],
                'control_lot' => $data['control_lot'] ?? $locked->control_lot,
                'observed_value' => $data['observed_value'],
                'expected_min' => $data['expected_min'],
                'expected_max' => $data['expected_max'],
                'passed' => $observed >= $min && $observed <= $max,
                'occurred_at' => $data['occurred_at'],
                'recorded_by' => $actor->id,
            ]);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.lab_qc_recorded', $qc, [
                'run_uuid' => $locked->uuid,
                'sequence' => $qc->sequence,
                'control_name' => $qc->control_name,
                'passed' => $qc->passed,
            ], 'Server-evaluated lab QC result', $request);

            return $qc;
        }, 3);
    }

    public function decide(RegulatedLabRun $run, User $actor, array $data, ?Request $request = null): RegulatedLabQcDecision
    {
        $run->loadMissing('specimen');
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($run->specimen->subject_id);
        $this->operationalGate->assertCaptureAllowed($subject);
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $release = $this->executionGate->active($subject->study, 'psp');
        if ($release->id !== $run->execution_release_id) {
            throw ValidationException::withMessages(['execution_release' => 'Run nie należy do aktywnego execution release.']);
        }

        return DB::transaction(function () use ($run, $actor, $data, $request, $subject): RegulatedLabQcDecision {
            $locked = RegulatedLabRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== 'open' || $locked->qcDecisions()->exists()) {
                throw ValidationException::withMessages(['status' => 'Run ma już decyzję QC albo nie jest otwarty.']);
            }
            $results = $locked->qcResults()->lockForUpdate()->get();
            if ($results->isEmpty()) {
                throw ValidationException::withMessages(['qc' => 'Decyzja QC wymaga co najmniej jednego wyniku kontroli.']);
            }
            $hasFailure = $results->contains(fn (RegulatedLabQcResult $qc): bool => ! $qc->passed);
            $requested = $data['decision'];
            if ($requested === 'accepted' && $hasFailure) {
                throw ValidationException::withMessages(['decision' => 'Run z niezaliczonym QC wymaga kontrolowanego override.']);
            }
            if ($requested === 'override_requested' && ! $hasFailure) {
                throw ValidationException::withMessages(['decision' => 'Override jest dozwolony tylko dla niezaliczonego QC.']);
            }
            $decisionValue = $requested === 'override_requested' ? 'pending_override' : $requested;
            $decision = RegulatedLabQcDecision::query()->create([
                'uuid' => (string) Str::uuid(),
                'lab_run_id' => $locked->id,
                'study_id' => $locked->study_id,
                'version' => 1,
                'decision' => $decisionValue,
                'reason' => $data['reason'],
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);
            $locked->update([
                'status' => $decisionValue === 'pending_override' ? 'pending_override' : $decisionValue,
                'completed_at' => $decisionValue === 'pending_override' ? null : now(),
            ]);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.lab_qc_decided', $decision, [
                'run_uuid' => $locked->uuid,
                'decision' => $decision->decision,
                'qc_count' => $results->count(),
                'failed_count' => $results->where('passed', false)->count(),
            ], $data['reason'], $request);

            return $decision;
        }, 3);
    }

    public function approveOverride(RegulatedLabQcDecision $decision, User $actor, ?Request $request = null): RegulatedLabQcDecision
    {
        $decision->loadMissing('labRun.specimen');
        $run = $decision->labRun;
        $subject = Subject::query()->with(['study.tenant', 'site'])->findOrFail($run->specimen->subject_id);
        $this->operationalGate->assertCaptureAllowed($subject);
        $this->access->assertScope($actor, $subject->study, 'ivdr', RegulatedAccessService::IVDR_LABORATORY, $subject->site);
        $release = $this->executionGate->active($subject->study, 'psp');
        if ($release->id !== $run->execution_release_id || $decision->decided_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Override wymaga aktywnego releasu i niezależnego zatwierdzającego.']);
        }

        return DB::transaction(function () use ($decision, $actor, $request, $subject): RegulatedLabQcDecision {
            $lockedRun = RegulatedLabRun::query()->lockForUpdate()->findOrFail($decision->lab_run_id);
            $locked = RegulatedLabQcDecision::query()->lockForUpdate()->findOrFail($decision->id);
            if ($lockedRun->status !== 'pending_override' || $locked->decision !== 'pending_override') {
                throw ValidationException::withMessages(['status' => 'Decyzja nie oczekuje na zatwierdzenie override.']);
            }
            $locked->update([
                'decision' => 'override_accepted',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);
            $lockedRun->update(['status' => 'accepted', 'completed_at' => now()]);
            $this->audit->record($subject->study->tenant, $subject->study, $actor, 'ivdr.lab_qc_override_approved', $locked, [
                'run_uuid' => $lockedRun->uuid,
                'decision_uuid' => $locked->uuid,
            ], 'Independent QC override approval', $request);

            return $locked->fresh();
        }, 3);
    }
}
