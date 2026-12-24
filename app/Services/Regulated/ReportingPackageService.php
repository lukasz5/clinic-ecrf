<?php

namespace App\Services\Regulated;

use App\Models\E2bTransmission;
use App\Models\PvReconciliationRun;
use App\Models\RegulatedReportingPackage;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatoryNotification;
use App\Models\Study;
use App\Models\SusarSnapshot;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ReportingPackageService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
    ) {}

    public function prepare(Study $study, User $actor, array $data): RegulatedReportingPackage
    {
        $this->access->assertScope($actor, $study, 'ctr_pv', RegulatedAccessService::PV_CASE);
        $from = CarbonImmutable::parse($data['reporting_period_from'])->startOfDay();
        $to = CarbonImmutable::parse($data['reporting_period_to'])->endOfDay();
        $cutoff = CarbonImmutable::parse($data['data_cutoff_at'])->utc();
        if ($to->lessThan($from) || $cutoff->lessThan($to->startOfDay()) || $cutoff->isFuture()) {
            throw ValidationException::withMessages(['data_cutoff_at' => 'Data cutoff musi być zakończona, nieprzyszła i nie wcześniejsza niż okres raportowy.']);
        }

        return DB::transaction(function () use ($study, $actor, $data, $from, $to, $cutoff): RegulatedReportingPackage {
            $this->beginConsistentSnapshot();
            $evidence = $data['package_type'] === 'ctis'
                ? $this->ctisEvidence($study, $from, $to, $cutoff)
                : $this->dsurEvidence($study, $from, $to, $cutoff);
            $snapshot = [
                'contract' => 'clinic-regulated-reporting-package.v1',
                'submission_mode' => 'technical_package_only_no_api_submission',
                'study_id' => $study->id,
                'package_type' => $data['package_type'],
                'reporting_period_from' => $from->toDateString(),
                'reporting_period_to' => $to->toDateString(),
                'data_cutoff_at' => $cutoff->toIso8601String(),
                ...$evidence,
            ];
            $snapshotHash = hash('sha256', CanonicalJson::encode($snapshot));
            $package = RegulatedReportingPackage::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'package_type' => $data['package_type'],
                'reporting_period_from' => $from->toDateString(),
                'reporting_period_to' => $to->toDateString(),
                'data_cutoff_at' => $cutoff,
                'source_hashes' => $evidence['source_hashes'],
                'counts_snapshot' => $evidence['counts'],
                'listing_snapshot' => $evidence['listing'],
                'snapshot_sha256' => $snapshotHash,
                'status' => 'draft',
                'prepared_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'regulated.reporting_package_prepared', $package, [
                'package_type' => $package->package_type,
                'reporting_period_from' => $from->toDateString(),
                'reporting_period_to' => $to->toDateString(),
                'data_cutoff_at' => $cutoff->toIso8601String(),
                'snapshot_sha256' => $snapshotHash,
                'counts' => $evidence['counts'],
                'submission_mode' => 'technical_package_only_no_api_submission',
            ], 'Immutable CTIS or DSUR technical evidence package; no external submission performed');

            return $package;
        }, 3);
    }

    public function approve(RegulatedReportingPackage $package, User $actor): RegulatedReportingPackage
    {
        $package->loadMissing('study.tenant');
        $this->access->assertScope($actor, $package->study, 'ctr_pv', RegulatedAccessService::PV_CASE);

        return DB::transaction(function () use ($package, $actor): RegulatedReportingPackage {
            $locked = RegulatedReportingPackage::query()->lockForUpdate()->findOrFail($package->id);
            if ($locked->status !== 'draft' || $locked->prepared_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Pakiet wymaga statusu draft i niezależnego zatwierdzającego.']);
            }
            $snapshot = [
                'contract' => 'clinic-regulated-reporting-package.v1',
                'submission_mode' => 'technical_package_only_no_api_submission',
                'study_id' => $locked->study_id,
                'package_type' => $locked->package_type,
                'reporting_period_from' => $locked->reporting_period_from->toDateString(),
                'reporting_period_to' => $locked->reporting_period_to->toDateString(),
                'data_cutoff_at' => $locked->data_cutoff_at->toIso8601String(),
                'source_hashes' => $locked->source_hashes,
                'counts' => $locked->counts_snapshot,
                'listing' => $locked->listing_snapshot,
            ];
            if (! hash_equals($locked->snapshot_sha256, hash('sha256', CanonicalJson::encode($snapshot)))) {
                throw ValidationException::withMessages(['package' => 'Integralność snapshotu pakietu raportowego jest naruszona.']);
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now('UTC'),
            ]);
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'regulated.reporting_package_approved', $locked, [
                'package_type' => $locked->package_type,
                'snapshot_sha256' => $locked->snapshot_sha256,
                'submission_mode' => 'technical_package_only_no_api_submission',
            ], 'Independent approval of immutable CTIS or DSUR technical package');

            return $locked->fresh();
        }, 3);
    }

    /** @return array{source_hashes:array<string,mixed>,counts:array<string,int>,listing:array<string,mixed>} */
    private function ctisEvidence(Study $study, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $cutoff): array
    {
        $notifications = RegulatoryNotification::query()
            ->where('study_id', $study->id)
            ->whereBetween('clock_started_at', [$from, $to])
            ->where('created_at', '<=', $cutoff)
            ->with([
                'clockEvents' => fn ($query) => $query->where('occurred_at', '<=', $cutoff)
                    ->where('created_at', '<=', $cutoff)->orderBy('sequence'),
                'receipt' => fn ($query) => $query->where('submitted_at', '<=', $cutoff)
                    ->where('recorded_at', '<=', $cutoff)->where('created_at', '<=', $cutoff),
            ])
            ->orderBy('reference_number')
            ->get();
        $listing = $notifications->map(function (RegulatoryNotification $notification) use ($cutoff): array {
            $status = $this->notificationStatusAt($notification, $cutoff);

            return [
                'notification_uuid' => $notification->uuid,
                'reference_number' => $notification->reference_number,
                'notification_type' => $notification->notification_type,
                'clock_started_at' => $notification->clock_started_at->toIso8601String(),
                'deadline_at' => $notification->deadline_at->toIso8601String(),
                'status' => $status,
                'package_sha256' => $notification->package_prepared_at?->lte($cutoff) ? $notification->package_sha256 : null,
                'clock_event_hashes' => $notification->clockEvents->pluck('payload_sha256')->filter()->values()->all(),
                'manual_receipt_sha256' => $status === 'accepted' ? $notification->receipt?->receipt_sha256 : null,
            ];
        })->all();
        $listingCollection = collect($listing);
        $sourceHashes = collect($listing)->flatMap(fn (array $row): array => array_values(array_filter([
            $row['package_sha256'], $row['manual_receipt_sha256'], ...$row['clock_event_hashes'],
        ])))->sort()->values()->all();

        return [
            'source_hashes' => ['ctis_evidence' => $sourceHashes],
            'counts' => [
                'notifications' => $notifications->count(),
                'open_or_prepared' => $listingCollection->whereIn('status', ['open', 'prepared'])->count(),
                'approved' => $listingCollection->where('status', 'approved')->count(),
                'accepted_manual' => $listingCollection->where('status', 'accepted')->count(),
                'overdue_at_cutoff' => $listingCollection->filter(fn (array $row): bool => CarbonImmutable::parse($row['deadline_at'])->lt($cutoff)
                    && $row['status'] !== 'accepted')->count(),
            ],
            'listing' => [
                'notifications' => $listing,
                '_snapshot_boundary' => [
                    'notification_id' => (int) ($notifications->max('id') ?? 0),
                    'clock_event_id' => (int) ($notifications->flatMap->clockEvents->max('id') ?? 0),
                    'receipt_id' => (int) ($notifications->pluck('receipt')->filter()->max('id') ?? 0),
                ],
            ],
        ];
    }

    /** @return array{source_hashes:array<string,mixed>,counts:array<string,int>,listing:array<string,mixed>} */
    private function dsurEvidence(Study $study, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $cutoff): array
    {
        $cases = RegulatedSafetyCase::query()
            ->where('study_id', $study->id)
            ->whereBetween('sponsor_awareness_at', [$from, $to])
            ->where('created_at', '<=', $cutoff)
            ->with([
                'followups' => fn ($query) => $query->where('created_at', '<=', $cutoff)->orderBy('sequence'),
                'versions' => fn ($query) => $query->where('recorded_at', '<=', $cutoff)
                    ->where('created_at', '<=', $cutoff)->orderBy('version'),
                'transmissions' => fn ($query) => $query->where('created_at', '<=', $cutoff)->orderBy('id'),
                'transmissions.receipts' => fn ($query) => $query->where('received_at', '<=', $cutoff)
                    ->where('created_at', '<=', $cutoff)->orderBy('sequence'),
            ])
            ->orderBy('case_number')
            ->get();
        $susars = SusarSnapshot::query()
            ->where('study_id', $study->id)
            ->whereBetween('clock_started_at', [$from, $to])
            ->where('created_at', '<=', $cutoff)
            ->get();
        $pvRuns = PvReconciliationRun::query()
            ->where('study_id', $study->id)
            ->whereDate('period_from', '>=', $from->toDateString())
            ->whereDate('period_to', '<=', $to->toDateString())
            ->where('created_at', '<=', $cutoff)
            ->get();
        $caseListing = $cases->map(fn (RegulatedSafetyCase $case): array => [
            'case_number' => $case->case_number,
            'classification' => $case->classification,
            'sponsor_awareness_at' => $case->sponsor_awareness_at->toIso8601String(),
            'latest_version' => (int) $case->versions->max('version'),
            'version_hashes' => $case->versions->pluck('payload_sha256')->filter()->sort()->values()->all(),
            'followup_hashes' => $case->followups->pluck('payload_sha256')->filter()->sort()->values()->all(),
            'messages' => $case->transmissions
                ->map(fn (E2bTransmission $transmission): array => $this->transmissionAtCutoff($transmission, $cutoff))
                ->values()->all(),
        ])->all();
        $messages = collect($caseListing)->flatMap(fn (array $case): array => $case['messages']);
        $sourceHashes = [
            'case_versions' => $cases->flatMap(fn (RegulatedSafetyCase $case) => $case->versions->pluck('payload_sha256'))->filter()->sort()->values()->all(),
            'case_followups' => $cases->flatMap(fn (RegulatedSafetyCase $case) => $case->followups->pluck('payload_sha256'))->filter()->sort()->values()->all(),
            'susar_snapshots' => $susars->pluck('payload_sha256')->filter()->sort()->values()->all(),
            'e2b_messages' => $cases->flatMap(fn (RegulatedSafetyCase $case) => $case->transmissions->pluck('payload_sha256'))->filter()->sort()->values()->all(),
            'e2b_receipts' => $messages->flatMap(fn (array $message): array => $message['receipt_hashes'])->filter()->sort()->values()->all(),
            'pv_reconciliations' => $pvRuns->pluck('source_snapshot_sha256')->filter()->sort()->values()->all(),
        ];

        return [
            'source_hashes' => $sourceHashes,
            'counts' => [
                'safety_cases' => $cases->count(),
                'case_versions' => $cases->sum(fn (RegulatedSafetyCase $case): int => $case->versions->count()),
                'case_followups' => $cases->sum(fn (RegulatedSafetyCase $case): int => $case->followups->count()),
                'susar_snapshots' => $susars->count(),
                'e2b_messages' => $cases->sum(fn (RegulatedSafetyCase $case): int => $case->transmissions->count()),
                'e2b_acknowledged' => $messages->whereIn('status', ['ack', 'nack'])->count(),
                'pv_reconciliations' => $pvRuns->count(),
                'pv_reconciliations_approved' => $pvRuns->filter(fn (PvReconciliationRun $run): bool => $run->approved_at?->lte($cutoff) ?? false)->count(),
            ],
            'listing' => [
                'cases' => $caseListing,
                'susar' => $susars->map(fn (SusarSnapshot $snapshot): array => [
                    'uuid' => $snapshot->uuid,
                    'decision' => $snapshot->decision,
                    'initial_due_at' => $snapshot->initial_due_at->toIso8601String(),
                    'follow_up_due_at' => $snapshot->follow_up_due_at?->toIso8601String(),
                    'payload_sha256' => $snapshot->payload_sha256,
                ])->all(),
                'pv_reconciliations' => $pvRuns->map(fn (PvReconciliationRun $run): array => [
                    'uuid' => $run->uuid,
                    'period_from' => $run->period_from->toDateString(),
                    'period_to' => $run->period_to->toDateString(),
                    'status' => $run->approved_at?->lte($cutoff) ? 'approved' : 'unapproved_at_cutoff',
                    'source_snapshot_sha256' => $run->source_snapshot_sha256,
                ])->all(),
                '_snapshot_boundary' => [
                    'safety_case_id' => (int) ($cases->max('id') ?? 0),
                    'safety_version_id' => (int) ($cases->flatMap->versions->max('id') ?? 0),
                    'safety_followup_id' => (int) ($cases->flatMap->followups->max('id') ?? 0),
                    'susar_snapshot_id' => (int) ($susars->max('id') ?? 0),
                    'e2b_transmission_id' => (int) ($cases->flatMap->transmissions->max('id') ?? 0),
                    'e2b_receipt_id' => (int) ($cases->flatMap->transmissions->flatMap->receipts->max('id') ?? 0),
                    'pv_reconciliation_run_id' => (int) ($pvRuns->max('id') ?? 0),
                ],
            ],
        ];
    }

    private function notificationStatusAt(RegulatoryNotification $notification, CarbonImmutable $cutoff): string
    {
        if ($notification->accepted_at?->lte($cutoff) && $notification->receipt !== null) {
            return 'accepted';
        }
        if ($notification->approved_at?->lte($cutoff)) {
            return 'approved';
        }
        if ($notification->package_prepared_at?->lte($cutoff)) {
            return 'prepared';
        }

        return 'open';
    }

    /** @return array{message_identifier:string,status:string,ack_code:?string,payload_sha256:string,receipt_hashes:array<int,string>} */
    private function transmissionAtCutoff(E2bTransmission $transmission, CarbonImmutable $cutoff): array
    {
        $transport = $transmission->receipts->where('receipt_type', 'transport_result')->last();
        $acknowledgement = $transmission->receipts->where('receipt_type', 'acknowledgement')->last();
        $status = 'draft';
        if ($transmission->approved_at?->lte($cutoff)) {
            $status = 'approved';
        }
        if ($transmission->queued_at?->lte($cutoff)) {
            $status = 'queued';
        }
        if ($transport !== null) {
            $status = ($transport->receipt_payload['accepted_by_gateway'] ?? false) ? 'awaiting_ack' : 'transport_rejected';
        }
        $ackCode = null;
        if ($acknowledgement !== null) {
            $ackCode = $acknowledgement->receipt_payload['code'] ?? null;
            $status = $ackCode === 'ACK' ? 'ack' : 'nack';
        }

        return [
            'message_identifier' => $transmission->message_identifier,
            'status' => $status,
            'ack_code' => $ackCode,
            'payload_sha256' => $transmission->payload_sha256,
            'receipt_hashes' => $transmission->receipts->pluck('receipt_sha256')->filter()->sort()->values()->all(),
        ];
    }

    private function beginConsistentSnapshot(): void
    {
        if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }
}
