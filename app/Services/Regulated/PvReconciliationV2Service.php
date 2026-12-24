<?php

namespace App\Services\Regulated;

use App\Models\E2bTransmission;
use App\Models\PvReconciliationItem;
use App\Models\PvReconciliationRun;
use App\Models\RegulatedSafetyCase;
use App\Models\Study;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PvReconciliationV2Service
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly EvidenceSignatureVerifier $signatures,
        private readonly AuditTrailService $audit,
    ) {}

    public function reconcile(Study $study, User $actor, array $data): PvReconciliationRun
    {
        $this->access->assertScope($actor, $study, 'ctr_pv', RegulatedAccessService::PV_CASE);
        $periodFrom = CarbonImmutable::parse($data['period_from'])->startOfDay();
        $periodTo = CarbonImmutable::parse($data['period_to'])->endOfDay();
        if ($periodTo->lessThan($periodFrom)) {
            throw ValidationException::withMessages(['period_to' => 'Koniec okresu nie może poprzedzać początku.']);
        }

        [$sourceLines, $assignments] = $this->normalizeSourceLines($data['lines']);
        $sourceSnapshot = [
            'contract' => 'clinic-pv-reconciliation-source.v2',
            'study_id' => $study->id,
            'period_from' => $periodFrom->toDateString(),
            'period_to' => $periodTo->toDateString(),
            'source_system' => trim((string) $data['source_system']),
            'lines' => $sourceLines,
        ];
        $sourceHash = hash('sha256', CanonicalJson::encode($sourceSnapshot));
        if (! hash_equals(strtolower((string) $data['source_snapshot_sha256']), $sourceHash)) {
            throw ValidationException::withMessages(['source_snapshot_sha256' => 'Hash nie odpowiada canonical PV source snapshotowi.']);
        }
        $context = [
            'contract' => 'clinic-pv-reconciliation-context.v2',
            'study_id' => $study->id,
            'period_from' => $periodFrom->toDateString(),
            'period_to' => $periodTo->toDateString(),
            'source_system' => trim((string) $data['source_system']),
        ];
        $contextHash = hash('sha256', CanonicalJson::encode($context));
        $this->signatures->verify(
            'clinic-pv-reconciliation.v2',
            $contextHash,
            $sourceHash,
            $data['signing_key_id'],
            $data['detached_signature'],
        );

        $localLines = $this->localLines($study, $periodFrom, $periodTo);
        $items = $this->compare(
            $study,
            $sourceLines,
            $assignments,
            $localLines,
            (int) $data['default_owner_id'],
            CarbonImmutable::parse($data['default_due_at'])->utc(),
        );
        $unresolved = collect($items)->where('status', 'open')->count();

        return DB::transaction(function () use (
            $study,
            $actor,
            $data,
            $periodFrom,
            $periodTo,
            $sourceSnapshot,
            $sourceHash,
            $items,
            $unresolved,
        ): PvReconciliationRun {
            $run = PvReconciliationRun::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'period_from' => $periodFrom->toDateString(),
                'period_to' => $periodTo->toDateString(),
                'source_system' => trim((string) $data['source_system']),
                'source_snapshot' => $sourceSnapshot,
                'source_snapshot_sha256' => $sourceHash,
                'signing_key_id' => $data['signing_key_id'],
                'signature_algorithm' => 'ed25519',
                'detached_signature' => $data['detached_signature'],
                'line_count' => count($items),
                'unresolved_count' => $unresolved,
                'status' => $unresolved === 0 ? 'ready' : 'open',
                'performed_by' => $actor->id,
            ]);
            foreach ($items as $index => $item) {
                $lineEvidence = [
                    'source_snapshot_sha256' => $sourceHash,
                    'sequence' => $index + 1,
                    'line' => $item['source_line_snapshot'],
                ];
                PvReconciliationItem::query()->create([
                    ...$item,
                    'uuid' => (string) Str::uuid(),
                    'reconciliation_run_id' => $run->id,
                    'sequence' => $index + 1,
                    'source_line_sha256' => hash('sha256', CanonicalJson::encode($lineEvidence)),
                ]);
            }
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'pv.reconciliation_v2_performed', $run, [
                'period_from' => $periodFrom->toDateString(),
                'period_to' => $periodTo->toDateString(),
                'source_system' => $run->source_system,
                'source_snapshot_sha256' => $sourceHash,
                'line_count' => count($items),
                'unresolved_count' => $unresolved,
                'signature_algorithm' => 'ed25519',
                'signing_key_id' => $data['signing_key_id'],
            ], 'Signed PV case/version/message/ACK reconciliation snapshot');

            return $run->load('items');
        }, 3);
    }

    public function resolve(PvReconciliationItem $item, User $actor, array $data): PvReconciliationItem
    {
        $item->loadMissing('run.study.tenant');
        $study = $item->run->study;
        $this->access->assertScope($actor, $study, 'ctr_pv', RegulatedAccessService::PV_CASE);

        return DB::transaction(function () use ($item, $actor, $data, $study): PvReconciliationItem {
            $run = PvReconciliationRun::query()->lockForUpdate()->findOrFail($item->reconciliation_run_id);
            $locked = PvReconciliationItem::query()->lockForUpdate()->findOrFail($item->id);
            if ($run->status !== 'open' || $locked->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'Rozbieżność nie jest otwarta.']);
            }
            if ($locked->owner_id !== $actor->id) {
                abort(403, 'Rozbieżność może zamknąć wyłącznie przypisany właściciel.');
            }
            $resolvedAt = CarbonImmutable::now('UTC');
            $resolutionEvidence = [
                'contract' => 'clinic-pv-reconciliation-resolution.v2',
                'run_uuid' => $run->uuid,
                'item_uuid' => $locked->uuid,
                'source_line_sha256' => $locked->source_line_sha256,
                'resolution_code' => $data['resolution_code'],
                'resolution_notes' => $data['resolution_notes'],
                'resolved_by' => $actor->id,
                'resolved_at' => $resolvedAt->toIso8601String(),
            ];
            $locked->update([
                'status' => 'resolved',
                'resolution_code' => $data['resolution_code'],
                'resolution_notes' => $data['resolution_notes'],
                'resolution_evidence_sha256' => hash('sha256', CanonicalJson::encode($resolutionEvidence)),
                'resolved_by' => $actor->id,
                'resolved_at' => $resolvedAt,
            ]);
            $remaining = PvReconciliationItem::query()
                ->where('reconciliation_run_id', $run->id)
                ->where('status', 'open')
                ->count();
            if ($remaining === 0) {
                $run->update(['unresolved_count' => 0, 'status' => 'ready']);
            }
            $this->audit->record($study->tenant, $study, $actor, 'pv.reconciliation_v2_item_resolved', $locked, [
                'run_uuid' => $run->uuid,
                'item_uuid' => $locked->uuid,
                'discrepancy_type' => $locked->discrepancy_type,
                'resolution_code' => $locked->resolution_code,
                'resolution_evidence_sha256' => $locked->resolution_evidence_sha256,
                'remaining_open_count' => $remaining,
            ], 'Owned resolution of an individual signed PV reconciliation discrepancy');

            return $locked->fresh();
        }, 3);
    }

    public function approve(PvReconciliationRun $run, User $actor): PvReconciliationRun
    {
        $run->loadMissing('study.tenant');
        $this->access->assertScope($actor, $run->study, 'ctr_pv', RegulatedAccessService::PV_CASE);

        return DB::transaction(function () use ($run, $actor): PvReconciliationRun {
            $locked = PvReconciliationRun::query()->lockForUpdate()->findOrFail($run->id);
            $open = PvReconciliationItem::query()
                ->where('reconciliation_run_id', $locked->id)
                ->where('status', 'open')
                ->exists();
            if ($locked->status !== 'ready' || $locked->unresolved_count !== 0 || $open
                || $locked->performed_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Approval wymaga innej osoby i zera unresolved items.']);
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now('UTC'),
            ]);
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'pv.reconciliation_v2_approved', $locked, [
                'source_snapshot_sha256' => $locked->source_snapshot_sha256,
                'line_count' => $locked->line_count,
                'unresolved_count' => 0,
            ], 'Independent approval after all PV discrepancies were resolved');

            return $locked->fresh();
        }, 3);
    }

    /** @return array{0:array<int,array<string,mixed>>,1:array<string,array<string,mixed>>} */
    private function normalizeSourceLines(array $lines): array
    {
        $source = [];
        $assignments = [];
        foreach ($lines as $line) {
            $normalized = [
                'case_number' => trim((string) $line['case_number']),
                'case_version' => (int) $line['case_version'],
                'message_identifier' => isset($line['message_identifier']) ? trim((string) $line['message_identifier']) : null,
                'ack_code' => isset($line['ack_code']) ? trim((string) $line['ack_code']) : null,
            ];
            $key = $this->lineKey($normalized);
            if (isset($assignments[$key])) {
                throw ValidationException::withMessages(['lines' => 'PV source snapshot zawiera zduplikowany case/version/message.']);
            }
            $source[] = $normalized;
            $assignments[$key] = [
                'owner_id' => $line['owner_id'] ?? null,
                'due_at' => $line['due_at'] ?? null,
            ];
        }
        usort($source, fn (array $a, array $b): int => $this->lineKey($a) <=> $this->lineKey($b));

        return [$source, $assignments];
    }

    /** @return Collection<int,array<string,mixed>> */
    private function localLines(Study $study, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $cases = RegulatedSafetyCase::query()
            ->where('study_id', $study->id)
            ->whereBetween('sponsor_awareness_at', [$from, $to])
            ->with(['versions', 'transmissions'])
            ->orderBy('case_number')
            ->get();

        return $cases->flatMap(function (RegulatedSafetyCase $case): array {
            if ($case->transmissions->isEmpty()) {
                $version = $case->versions->sortByDesc('version')->first();

                return [[
                    'case_number' => $case->case_number,
                    'case_version' => (int) ($version?->version ?? 0),
                    'message_identifier' => null,
                    'ack_code' => null,
                    'safety_case_version_id' => $version?->id,
                    'e2b_transmission_id' => null,
                ]];
            }

            return $case->transmissions->map(function (E2bTransmission $transmission) use ($case): array {
                $version = $case->versions->firstWhere('id', $transmission->safety_case_version_id)
                    ?? $case->versions->sortByDesc('version')->first();

                return [
                    'case_number' => $case->case_number,
                    'case_version' => (int) ($version?->version ?? 0),
                    'message_identifier' => $transmission->message_identifier,
                    'ack_code' => $transmission->ack_code,
                    'safety_case_version_id' => $version?->id,
                    'e2b_transmission_id' => $transmission->id,
                ];
            })->all();
        })->values();
    }

    /** @return array<int,array<string,mixed>> */
    private function compare(
        Study $study,
        array $sourceLines,
        array $assignments,
        Collection $localLines,
        int $defaultOwnerId,
        CarbonImmutable $defaultDueAt,
    ): array {
        $used = [];
        $items = [];
        foreach ($sourceLines as $source) {
            $exactIndex = $localLines->search(fn (array $local, int $index): bool => ! isset($used[$index])
                && $local['case_number'] === $source['case_number']
                && $local['case_version'] === $source['case_version']
                && $local['message_identifier'] === $source['message_identifier']);
            $local = $exactIndex === false ? null : $localLines->get($exactIndex);
            if ($local) {
                $used[$exactIndex] = true;
            }
            $discrepancy = null;
            if (! $local) {
                $caseMatch = $localLines->first(fn (array $candidate): bool => $candidate['case_number'] === $source['case_number']);
                $versionMatch = $localLines->first(fn (array $candidate): bool => $candidate['case_number'] === $source['case_number']
                    && $candidate['case_version'] === $source['case_version']);
                $discrepancy = ! $caseMatch ? 'missing_local_case'
                    : (! $versionMatch ? 'case_version_mismatch' : 'message_identifier_mismatch');
                $local = $versionMatch ?? $caseMatch;
            } elseif (($local['ack_code'] ?? null) !== $source['ack_code']) {
                $discrepancy = 'ack_mismatch';
            }
            $assignment = $assignments[$this->lineKey($source)];
            $items[] = $this->item(
                $study,
                $source,
                $local,
                $discrepancy,
                $assignment['owner_id'] ?? $defaultOwnerId,
                $assignment['due_at'] ?? $defaultDueAt,
            );
        }

        foreach ($localLines as $index => $local) {
            if (isset($used[$index])) {
                continue;
            }
            $source = [
                'origin' => 'local_expected_missing_from_source',
                'case_number' => $local['case_number'],
                'case_version' => $local['case_version'],
                'message_identifier' => $local['message_identifier'],
                'ack_code' => null,
            ];
            $items[] = $this->item($study, $source, $local, 'missing_external_line', $defaultOwnerId, $defaultDueAt);
        }

        return $items;
    }

    /** @return array<string,mixed> */
    private function item(
        Study $study,
        array $source,
        ?array $local,
        ?string $discrepancy,
        mixed $ownerId,
        mixed $dueAt,
    ): array {
        $owner = null;
        $due = null;
        if ($discrepancy !== null) {
            $owner = User::query()->findOrFail((int) $ownerId);
            $this->access->assertScope($owner, $study, 'ctr_pv', RegulatedAccessService::PV_CASE);
            $due = $dueAt instanceof CarbonImmutable ? $dueAt : CarbonImmutable::parse((string) $dueAt)->utc();
        }

        return [
            'case_number' => $source['case_number'],
            'safety_case_version_id' => $local['safety_case_version_id'] ?? null,
            'e2b_transmission_id' => $local['e2b_transmission_id'] ?? null,
            'external_message_identifier' => $source['message_identifier'] ?? null,
            'external_ack_code' => $source['ack_code'] ?? null,
            'local_ack_code' => $local['ack_code'] ?? null,
            'discrepancy_type' => $discrepancy,
            'status' => $discrepancy === null ? 'matched' : 'open',
            'owner_id' => $owner?->id,
            'due_at' => $due,
            'source_line_snapshot' => $source,
        ];
    }

    private function lineKey(array $line): string
    {
        return implode('|', [
            $line['case_number'],
            (string) $line['case_version'],
            (string) ($line['message_identifier'] ?? ''),
        ]);
    }
}
