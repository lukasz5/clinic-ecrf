<?php

namespace App\Services\Regulated;

use App\Models\ImpAccountabilityEntry;
use App\Models\ImpBatch;
use App\Models\ImpProduct;
use App\Models\ImpReconciliation;
use App\Models\ImpShipment;
use App\Models\ImpSupplyEvent;
use App\Models\RtmsKit;
use App\Models\Study;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ImpSupplyService
{
    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
    ) {}

    public function createProduct(Study $study, User $actor, array $data): ImpProduct
    {
        $this->assertUnblinded($actor, $study);
        $product = ImpProduct::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'product_code' => $data['product_code'], 'blinded_name' => $data['blinded_name'],
            'treatment_arm' => $data['treatment_arm'], 'description' => $data['description'] ?? null,
            'status' => 'active', 'created_by' => $actor->id,
        ]);
        $study->loadMissing('tenant');
        $this->audit->record($study->tenant, $study, $actor, 'imp.product_registered', $product, [
            'product_code' => $product->product_code, 'blinded_name' => $product->blinded_name,
        ], 'Unblinded IMP product definition; treatment arm excluded from audit');

        return $product;
    }

    public function createBatch(ImpProduct $product, User $actor, array $data): ImpBatch
    {
        $study = Study::query()->findOrFail($product->study_id);
        $this->assertUnblinded($actor, $study);
        if ($product->status !== 'active') {
            throw ValidationException::withMessages(['product' => 'Partię można utworzyć tylko dla aktywnego produktu.']);
        }
        $batch = ImpBatch::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'imp_product_id' => $product->id, 'batch_number' => $data['batch_number'],
            'expires_at' => $data['expires_at'], 'released_quantity' => $data['released_quantity'],
            'qp_status' => 'pending', 'created_by' => $actor->id,
        ]);
        $study->loadMissing('tenant');
        $this->audit->record($study->tenant, $study, $actor, 'imp.batch_registered', $batch, [
            'batch_number' => $batch->batch_number, 'expires_at' => $batch->expires_at->toDateString(),
            'released_quantity' => $batch->released_quantity, 'qp_status' => 'pending',
        ], 'IMP batch awaits independent QP decision');

        return $batch;
    }

    public function qpDecision(ImpBatch $batch, User $actor, string $decision, array $evidence): ImpBatch
    {
        $study = Study::query()->findOrFail($batch->study_id);
        $this->assertUnblinded($actor, $study);
        if ($batch->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'QP decision musi wykonać inna osoba niż rejestrująca partię.']);
        }
        $decidedAt = CarbonImmutable::now('UTC');
        $document = [
            'contract' => 'clinic-imp-qp-release.v1', 'batch_uuid' => $batch->uuid,
            'decision' => $decision, 'evidence' => $evidence, 'decided_by' => $actor->id,
            'decided_at' => $decidedAt->toIso8601String(),
        ];

        return DB::transaction(function () use ($batch, $actor, $decision, $evidence, $document, $study, $decidedAt): ImpBatch {
            $locked = ImpBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($locked->qp_status !== 'pending' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['status' => 'Partia nie oczekuje na niezależną decyzję QP.']);
            }
            $locked->update([
                'qp_status' => $decision, 'qp_release_evidence' => $evidence,
                'qp_evidence_sha256' => hash('sha256', CanonicalJson::encode($document)),
                'qp_decided_by' => $actor->id, 'qp_decided_at' => $decidedAt,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'imp.batch_qp_decided', $locked, [
                'batch_number' => $locked->batch_number, 'decision' => $decision,
                'qp_evidence_sha256' => $locked->qp_evidence_sha256,
            ], 'Independent QP batch release or rejection');

            return $locked->fresh();
        }, 3);
    }

    public function dispatch(ImpBatch $batch, User $actor, array $data): ImpShipment
    {
        $study = Study::query()->findOrFail($batch->study_id);
        $site = StudySite::query()->where('study_id', $study->id)->findOrFail($data['destination_site_id']);
        $this->assertUnblinded($actor, $study);
        if ($batch->qp_status !== 'released' || $batch->expires_at->isPast()) {
            throw ValidationException::withMessages(['batch' => 'Wysyłka wymaga niewygasłej partii zwolnionej przez QP.']);
        }
        $alreadyDispatched = (int) ImpShipment::query()->where('imp_batch_id', $batch->id)->sum('quantity');
        if ($alreadyDispatched + (int) $data['quantity'] > $batch->released_quantity) {
            throw ValidationException::withMessages(['quantity' => 'Wysyłka przekracza ilość zwolnioną przez QP.']);
        }
        $dispatchedAt = CarbonImmutable::now('UTC');
        $document = [
            'contract' => 'clinic-imp-shipment.v1', 'batch_uuid' => $batch->uuid,
            'shipment_number' => $data['shipment_number'], 'origin_depot' => $data['origin_depot'],
            'destination_site_id' => $site->id, 'quantity' => (int) $data['quantity'],
            'evidence' => $data['dispatch_evidence'], 'dispatched_by' => $actor->id,
            'dispatched_at' => $dispatchedAt->toIso8601String(),
        ];

        return DB::transaction(function () use ($batch, $actor, $data, $site, $study, $dispatchedAt, $document): ImpShipment {
            $lockedBatch = ImpBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $already = (int) ImpShipment::query()->where('imp_batch_id', $lockedBatch->id)->sum('quantity');
            if ($lockedBatch->qp_status !== 'released' || $already + (int) $data['quantity'] > $lockedBatch->released_quantity) {
                throw ValidationException::withMessages(['quantity' => 'Partia nie jest dostępna w żądanej ilości.']);
            }
            $shipment = ImpShipment::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
                'imp_batch_id' => $lockedBatch->id, 'destination_site_id' => $site->id,
                'shipment_number' => $data['shipment_number'], 'origin_depot' => $data['origin_depot'],
                'quantity' => $data['quantity'], 'status' => 'dispatched',
                'dispatch_evidence' => $data['dispatch_evidence'],
                'dispatch_sha256' => hash('sha256', CanonicalJson::encode($document)),
                'dispatched_by' => $actor->id, 'dispatched_at' => $dispatchedAt,
            ]);
            $event = $this->event($shipment, 'dispatched', (float) $shipment->quantity, $data['dispatch_evidence'], $actor);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'imp.shipment_dispatched', $shipment, [
                'shipment_number' => $shipment->shipment_number, 'destination_site_id' => $site->id,
                'quantity' => $shipment->quantity, 'event_sha256' => $event->event_sha256,
            ], 'Append-only depot-to-site shipment dispatch');

            return $shipment;
        }, 3);
    }

    public function receive(ImpShipment $shipment, User $actor, array $data): ImpShipment
    {
        $study = Study::query()->findOrFail($shipment->study_id);
        $site = StudySite::query()->findOrFail($shipment->destination_site_id);
        $this->access->assertScope($actor, $study, 'imp_accountability', RegulatedAccessService::IMP_SUPPLY, $site);
        if ($shipment->dispatched_by === $actor->id) {
            throw ValidationException::withMessages(['receipt' => 'Odbiór musi potwierdzić osoba inna niż wysyłająca.']);
        }
        $receivedAt = CarbonImmutable::now('UTC');
        $receiptDocument = [
            'contract' => 'clinic-imp-shipment-receipt.v1', 'shipment_uuid' => $shipment->uuid,
            'evidence' => $data['receipt_evidence'], 'received_by' => $actor->id,
            'received_at' => $receivedAt->toIso8601String(),
        ];
        $temperatureDocument = [
            'shipment_uuid' => $shipment->uuid, 'excursion' => (bool) $data['temperature_excursion'],
            'evidence' => $data['temperature_evidence'],
        ];

        return DB::transaction(function () use ($shipment, $actor, $data, $study, $receivedAt, $receiptDocument, $temperatureDocument): ImpShipment {
            $locked = ImpShipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if ($locked->status !== 'dispatched' || $locked->dispatched_by === $actor->id) {
                throw ValidationException::withMessages(['status' => 'Wysyłka nie oczekuje na niezależny odbiór.']);
            }
            $status = $data['temperature_excursion'] ? 'quarantined' : 'received';
            $locked->update([
                'status' => $status, 'receipt_evidence' => $data['receipt_evidence'],
                'receipt_sha256' => hash('sha256', CanonicalJson::encode($receiptDocument)),
                'received_by' => $actor->id, 'received_at' => $receivedAt,
                'temperature_excursion' => (bool) $data['temperature_excursion'],
                'temperature_evidence' => $data['temperature_evidence'],
                'temperature_sha256' => hash('sha256', CanonicalJson::encode($temperatureDocument)),
            ]);
            $event = $this->event($locked, $status, (float) $locked->quantity, [
                'receipt' => $data['receipt_evidence'], 'temperature' => $data['temperature_evidence'],
                'temperature_excursion' => (bool) $data['temperature_excursion'],
            ], $actor);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'imp.shipment_received', $locked, [
                'shipment_number' => $locked->shipment_number, 'status' => $status,
                'temperature_excursion' => (bool) $data['temperature_excursion'],
                'event_sha256' => $event->event_sha256,
            ], 'Independent site receipt with temperature evidence');

            return $locked->fresh();
        }, 3);
    }

    public function decideQuarantine(ImpShipment $shipment, User $actor, string $decision, array $evidence): ImpShipment
    {
        $study = Study::query()->findOrFail($shipment->study_id);
        $this->assertUnblinded($actor, $study);
        if (in_array($actor->id, [$shipment->dispatched_by, $shipment->received_by], true)) {
            throw ValidationException::withMessages(['approval' => 'Decyzję po excursion musi podjąć niezależna osoba.']);
        }
        $decidedAt = CarbonImmutable::now('UTC');
        $document = [
            'contract' => 'clinic-imp-quarantine-decision.v1', 'shipment_uuid' => $shipment->uuid,
            'decision' => $decision, 'evidence' => $evidence, 'decided_by' => $actor->id,
            'decided_at' => $decidedAt->toIso8601String(),
        ];

        return DB::transaction(function () use ($shipment, $actor, $decision, $evidence, $study, $decidedAt, $document): ImpShipment {
            $locked = ImpShipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if ($locked->status !== 'quarantined' || in_array($actor->id, [$locked->dispatched_by, $locked->received_by], true)) {
                throw ValidationException::withMessages(['status' => 'Wysyłka nie oczekuje na niezależną decyzję kwarantanny.']);
            }
            $locked->update([
                'status' => $decision, 'quarantine_decided_by' => $actor->id,
                'quarantine_decided_at' => $decidedAt, 'quarantine_decision_evidence' => $evidence,
                'quarantine_decision_sha256' => hash('sha256', CanonicalJson::encode($document)),
            ]);
            $event = $this->event($locked, 'quarantine_'.$decision, (float) $locked->quantity, $evidence, $actor);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'imp.shipment_quarantine_decided', $locked, [
                'shipment_number' => $locked->shipment_number, 'decision' => $decision,
                'event_sha256' => $event->event_sha256,
            ], 'Independent temperature-excursion disposition');

            return $locked->fresh();
        }, 3);
    }

    /** @return array{batch:ImpBatch,shipment:ImpShipment,product:ImpProduct,binding_sha256:string} */
    public function assertKitBinding(Study $study, User $actor, array $data): array
    {
        if (! isset($data['imp_batch_id'], $data['imp_shipment_id'], $data['study_site_id'])) {
            throw ValidationException::withMessages(['imp_batch_id' => 'Supply v2 wymaga partii, wysyłki i ośrodka.']);
        }
        $batch = ImpBatch::query()->with('product')->lockForUpdate()->findOrFail($data['imp_batch_id']);
        $shipment = ImpShipment::query()->lockForUpdate()->findOrFail($data['imp_shipment_id']);
        if ($batch->study_id !== $study->id || $shipment->study_id !== $study->id
            || $shipment->imp_batch_id !== $batch->id || $shipment->destination_site_id !== (int) $data['study_site_id']
            || $batch->qp_status !== 'released' || ! in_array($shipment->status, ['received', 'released'], true)
            || $batch->expires_at->isPast()
            || $batch->product->treatment_arm !== $data['treatment_arm']) {
            throw ValidationException::withMessages(['supply' => 'Zestaw nie odpowiada zwolnionej partii i odebranej, niekwarantannowej wysyłce.']);
        }
        // The shipment row is locked above and serializes kit binding. PostgreSQL
        // rejects COUNT(...) FOR UPDATE, so the aggregate itself must remain unlocked.
        $bound = RtmsKit::query()->where('imp_shipment_id', $shipment->id)->count();
        if ($bound >= $shipment->quantity) {
            throw ValidationException::withMessages(['imp_shipment_id' => 'Wszystkie jednostki wysyłki są już związane z zestawami.']);
        }
        $document = [
            'contract' => 'clinic-imp-kit-binding.v1', 'study_id' => $study->id,
            'batch_uuid' => $batch->uuid, 'shipment_uuid' => $shipment->uuid,
            'kit_code' => $data['kit_code'], 'blinded_label' => $data['blinded_label'],
            'site_id' => (int) $data['study_site_id'], 'bound_by' => $actor->id,
        ];

        return [
            'batch' => $batch, 'shipment' => $shipment, 'product' => $batch->product,
            'binding_sha256' => hash('sha256', CanonicalJson::encode($document)),
        ];
    }

    public function prepareReconciliation(Study $study, User $actor, array $data): ImpReconciliation
    {
        $this->assertUnblinded($actor, $study);
        $siteId = $data['study_site_id'] ?? null;
        $batchId = $data['imp_batch_id'] ?? null;
        $cutoff = CarbonImmutable::parse($data['cutoff_at'])->utc();
        if ($cutoff->isFuture()) {
            throw ValidationException::withMessages(['cutoff_at' => 'Cutoff reconciliation nie może być w przyszłości.']);
        }

        return DB::transaction(function () use ($study, $actor, $data, $siteId, $batchId, $cutoff): ImpReconciliation {
            $this->beginConsistentSnapshot();
            $shipments = ImpShipment::query()->where('study_id', $study->id)
                ->where('dispatched_at', '<=', $cutoff)
                ->where('created_at', '<=', $cutoff)
                ->when($siteId, fn ($query) => $query->where('destination_site_id', $siteId))
                ->when($batchId, fn ($query) => $query->where('imp_batch_id', $batchId))
                ->orderBy('id')->lockForUpdate()->get();
            $kits = RtmsKit::query()->where('study_id', $study->id)
                ->where('created_at', '<=', $cutoff)
                ->when($siteId, fn ($query) => $query->where('study_site_id', $siteId))
                ->when($batchId, fn ($query) => $query->where('imp_batch_id', $batchId))
                ->orderBy('id')->lockForUpdate()->get();
            $shipmentEvents = ImpSupplyEvent::query()->where('study_id', $study->id)
                ->whereIn('imp_shipment_id', $shipments->pluck('id'))
                ->where('occurred_at', '<=', $cutoff)->where('created_at', '<=', $cutoff)
                ->orderBy('imp_shipment_id')->orderBy('sequence')->get();
            $kitEvents = ImpAccountabilityEntry::query()->where('study_id', $study->id)
                ->whereIn('kit_id', $kits->pluck('id'))
                ->where('recorded_at', '<=', $cutoff)->where('created_at', '<=', $cutoff)
                ->orderBy('kit_id')->orderBy('sequence')->get();
            $shipmentEventsById = $shipmentEvents->groupBy('imp_shipment_id');
            $kitEventsById = $kitEvents->groupBy('kit_id');
            $shipmentStates = $shipments->mapWithKeys(function (ImpShipment $shipment) use ($shipmentEventsById): array {
                $eventType = $shipmentEventsById->get($shipment->id)?->last()?->event_type ?? 'dispatched';
                $state = match ($eventType) {
                    'received' => 'received',
                    'quarantined' => 'quarantined',
                    'quarantine_released' => 'released',
                    'quarantine_rejected' => 'rejected',
                    default => 'dispatched',
                };

                return [$shipment->id => $state];
            });
            $kitStates = $kits->mapWithKeys(function (RtmsKit $kit) use ($kitEventsById, $cutoff): array {
                $action = $kitEventsById->get($kit->id)
                    ?->whereIn('action', ['received', 'dispensed', 'returned', 'destroyed'])
                    ->last()?->action;
                $state = match ($action) {
                    'received' => 'available',
                    'dispensed' => 'dispensed',
                    'returned' => 'returned',
                    'destroyed' => 'destroyed',
                    default => $kit->updated_at?->lte($cutoff) ? $kit->status : 'unknown',
                };

                return [$kit->id => $state];
            });
            $boundary = [
                'shipment_id' => (int) ($shipments->max('id') ?? 0),
                'shipment_event_id' => (int) ($shipmentEvents->max('id') ?? 0),
                'kit_id' => (int) ($kits->max('id') ?? 0),
                'kit_event_id' => (int) ($kitEvents->max('id') ?? 0),
            ];
            $counts = [
                'shipments' => $shipments->count(),
                'shipped_units' => (int) $shipments->sum('quantity'),
                'quarantined_shipments' => $shipmentStates->filter(fn (string $state): bool => $state === 'quarantined')->count(),
                'rejected_shipments' => $shipmentStates->filter(fn (string $state): bool => $state === 'rejected')->count(),
                'registered_kits' => $kits->count(),
                'available_kits' => $kitStates->filter(fn (string $state): bool => $state === 'available')->count(),
                'dispensed_kits' => $kitStates->filter(fn (string $state): bool => $state === 'dispensed')->count(),
                'returned_kits' => $kitStates->filter(fn (string $state): bool => $state === 'returned')->count(),
                'destroyed_kits' => $kitStates->filter(fn (string $state): bool => $state === 'destroyed')->count(),
                '_snapshot_boundary' => $boundary,
            ];
            $unresolved = [];
            foreach ($shipments as $shipment) {
                $state = $shipmentStates->get($shipment->id);
                if ($state === 'quarantined') {
                    $unresolved[] = ['type' => 'shipment_quarantined', 'shipment_uuid' => $shipment->uuid];
                } elseif ($state === 'rejected' && $kits->contains('imp_shipment_id', $shipment->id)) {
                    $unresolved[] = ['type' => 'kit_bound_to_rejected_shipment', 'shipment_uuid' => $shipment->uuid];
                }
            }
            if ($data['reconciliation_type'] === 'closeout') {
                foreach ($kits as $kit) {
                    if ($kitStates->get($kit->id) !== 'destroyed') {
                        $unresolved[] = ['type' => 'kit_not_destroyed_at_closeout', 'kit_uuid' => $kit->uuid];
                    }
                }
            }
            $snapshot = [
                'contract' => 'clinic-imp-reconciliation.v1', 'study_id' => $study->id,
                'study_site_id' => $siteId, 'imp_batch_id' => $batchId,
                'reconciliation_type' => $data['reconciliation_type'], 'cutoff_at' => $cutoff->toIso8601String(),
                'counts' => $counts, 'unresolved_items' => $unresolved,
                'shipment_event_hashes' => $shipmentEvents->pluck('event_sha256')->sort()->values()->all(),
                'kit_event_hashes' => $kitEvents->pluck('event_sha256')->filter()->sort()->values()->all(),
            ];
            $reconciliation = ImpReconciliation::query()->create([
                'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
                'study_site_id' => $siteId, 'imp_batch_id' => $batchId,
                'reconciliation_type' => $data['reconciliation_type'], 'cutoff_at' => $cutoff,
                'counts_snapshot' => $counts, 'unresolved_items' => $unresolved,
                'unresolved_count' => count($unresolved),
                'snapshot_sha256' => hash('sha256', CanonicalJson::encode($snapshot)),
                'status' => $unresolved === [] ? 'ready' : 'open', 'prepared_by' => $actor->id,
            ]);
            $study->loadMissing('tenant');
            $this->audit->record($study->tenant, $study, $actor, 'imp.reconciliation_prepared', $reconciliation, [
                'reconciliation_type' => $reconciliation->reconciliation_type,
                'unresolved_count' => $reconciliation->unresolved_count,
                'snapshot_sha256' => $reconciliation->snapshot_sha256,
                'snapshot_boundary' => $boundary,
            ], 'Immutable cutoff-bound IMP reconciliation or closeout snapshot');

            return $reconciliation;
        }, 3);
    }

    public function approveReconciliation(ImpReconciliation $reconciliation, User $actor): ImpReconciliation
    {
        $reconciliation->loadMissing('study');
        $this->assertUnblinded($actor, $reconciliation->study);

        return DB::transaction(function () use ($reconciliation, $actor): ImpReconciliation {
            $locked = ImpReconciliation::query()->lockForUpdate()->findOrFail($reconciliation->id);
            $locked->loadMissing('study.tenant');
            if ($locked->prepared_by === $actor->id || $locked->status !== 'ready' || $locked->unresolved_count !== 0) {
                throw ValidationException::withMessages(['approval' => 'Approval wymaga innej osoby i zera unresolved items.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now('UTC')]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'imp.reconciliation_approved', $locked, [
                'snapshot_sha256' => $locked->snapshot_sha256,
            ], 'Independent atomic approval of an IMP reconciliation or closeout snapshot');

            return $locked->fresh();
        }, 3);
    }

    private function assertUnblinded(User $actor, Study $study): void
    {
        $this->access->assertScope($actor, $study, 'imp_accountability', RegulatedAccessService::IMP_SUPPLY);
    }

    private function beginConsistentSnapshot(): void
    {
        if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }

    private function event(
        ImpShipment $shipment,
        string $eventType,
        ?float $quantity,
        array $evidence,
        User $actor,
        ?User $witness = null,
    ): ImpSupplyEvent {
        $last = ImpSupplyEvent::query()->where('imp_shipment_id', $shipment->id)->latest('sequence')->lockForUpdate()->first();
        $sequence = ((int) $last?->sequence) + 1;
        $occurredAt = CarbonImmutable::now('UTC');
        $payload = [
            'contract' => 'clinic-imp-supply-event.v1', 'shipment_uuid' => $shipment->uuid,
            'sequence' => $sequence, 'event_type' => $eventType, 'quantity' => $quantity,
            'evidence' => $evidence, 'previous_event_sha256' => $last?->event_sha256,
            'actor_id' => $actor->id, 'witnessed_by' => $witness?->id,
            'occurred_at' => $occurredAt->toIso8601String(),
        ];

        return ImpSupplyEvent::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $shipment->study_id,
            'imp_shipment_id' => $shipment->id, 'sequence' => $sequence,
            'event_type' => $eventType, 'quantity' => $quantity, 'evidence_payload' => $evidence,
            'previous_event_sha256' => $last?->event_sha256,
            'event_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            'actor_id' => $actor->id, 'witnessed_by' => $witness?->id, 'occurred_at' => $occurredAt,
        ]);
    }
}
