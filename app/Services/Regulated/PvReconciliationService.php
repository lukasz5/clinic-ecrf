<?php

namespace App\Services\Regulated;

use App\Models\PvReconciliation;
use App\Models\RegulatedSafetyCase;
use App\Models\Study;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PvReconciliationService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
        private readonly ProfileBLegacyWorkflowGuard $legacyWorkflows,
    ) {}

    public function reconcile(Study $study, User $actor, array $data): PvReconciliation
    {
        $this->access->assertScope($actor, $study, 'ctr_pv', RegulatedAccessService::PV_CASE);
        $this->legacyWorkflows->assertWriteAllowed($study, 'podpisanego reconciliation v2 z pozycjami i niezależnym approval');
        $external = collect($data['external_case_numbers'])->map(fn ($value) => trim((string) $value))->filter()->unique()->sort()->values();
        $edc = RegulatedSafetyCase::query()->where('study_id', $study->id)
            ->whereBetween('sponsor_awareness_at', [$data['period_from'].' 00:00:00', $data['period_to'].' 23:59:59'])
            ->pluck('case_number')->sort()->values();
        $discrepancies = [
            'missing_in_external' => $edc->diff($external)->values()->all(),
            'missing_in_edc' => $external->diff($edc)->values()->all(),
        ];
        $status = $discrepancies['missing_in_external'] === [] && $discrepancies['missing_in_edc'] === [] ? 'matched' : 'open';
        $evidence = ['period_from' => $data['period_from'], 'period_to' => $data['period_to'], 'external' => $external->all(), 'edc' => $edc->all()];

        return DB::transaction(function () use ($study, $actor, $data, $external, $edc, $discrepancies, $status, $evidence): PvReconciliation {
            $reconciliation = PvReconciliation::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
                'period_from' => $data['period_from'], 'period_to' => $data['period_to'],
                'external_source' => $data['external_source'], 'edc_case_count' => $edc->count(),
                'external_case_count' => $external->count(), 'discrepancies' => $discrepancies,
                'status' => $status, 'evidence_sha256' => hash('sha256', CanonicalJson::encode($evidence)),
                'performed_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'pv.reconciliation_performed', $reconciliation, [
                'status' => $status, 'discrepancies' => $discrepancies, 'evidence_sha256' => $reconciliation->evidence_sha256,
            ], 'PV source reconciliation snapshot');

            return $reconciliation;
        });
    }

    public function approve(PvReconciliation $reconciliation, User $actor): PvReconciliation
    {
        $reconciliation->loadMissing('study.tenant');
        $this->access->assertScope($actor, $reconciliation->study, 'ctr_pv', RegulatedAccessService::PV_CASE);
        $this->legacyWorkflows->assertWriteAllowed($reconciliation->study, 'podpisanego reconciliation v2 z pozycjami i niezależnym approval');
        if ($reconciliation->performed_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Reconciliation wymaga niezależnego zatwierdzenia.']);
        }
        if ($reconciliation->status !== 'matched') {
            throw ValidationException::withMessages(['status' => 'Nie można zatwierdzić reconciliation z otwartymi rozbieżnościami.']);
        }
        $reconciliation->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
        $this->audit->record($reconciliation->study->tenant, $reconciliation->study, $actor, 'pv.reconciliation_approved', $reconciliation, [
            'evidence_sha256' => $reconciliation->evidence_sha256,
        ], 'Independent PV reconciliation approval');

        return $reconciliation;
    }
}
