<?php

namespace App\Services\Regulated;

use App\Models\ImpAccountabilityEntry;
use App\Models\RtmsKit;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class ImpAccountabilityLedger
{
    public function append(
        RtmsKit $kit,
        ?Subject $subject,
        string $action,
        float $quantity,
        float $balanceAfter,
        string $reason,
        User $actor,
        ?User $witness = null,
        ?string $witnessEvidenceSha256 = null,
    ): ImpAccountabilityEntry {
        $last = ImpAccountabilityEntry::query()
            ->where('kit_id', $kit->id)
            ->latest('sequence')
            ->lockForUpdate()
            ->first();
        $recordedAt = CarbonImmutable::now('UTC');
        $sequence = ((int) $last?->sequence) + 1;
        $payload = [
            'contract' => 'clinic-imp-accountability.v2',
            'study_id' => $kit->study_id,
            'kit_uuid' => $kit->uuid,
            'subject_uuid' => $subject?->uuid,
            'sequence' => $sequence,
            'action' => $action,
            'quantity' => number_format($quantity, 3, '.', ''),
            'balance_after' => number_format($balanceAfter, 3, '.', ''),
            'reason' => $reason,
            'recorded_by' => $actor->id,
            'witnessed_by' => $witness?->id,
            'witness_evidence_sha256' => $witnessEvidenceSha256,
            'previous_event_sha256' => $last?->event_sha256,
            'recorded_at' => $recordedAt->toIso8601String(),
        ];

        return ImpAccountabilityEntry::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $kit->study_id,
            'kit_id' => $kit->id,
            'study_site_id' => $kit->study_site_id,
            'subject_id' => $subject?->id,
            'sequence' => $sequence,
            'action' => $action,
            'quantity' => $quantity,
            'balance_after' => $balanceAfter,
            'reason' => $reason,
            'recorded_by' => $actor->id,
            'witnessed_by' => $witness?->id,
            'witness_evidence_sha256' => $witnessEvidenceSha256,
            'previous_event_sha256' => $last?->event_sha256,
            'event_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            'recorded_at' => $recordedAt,
        ]);
    }
}
