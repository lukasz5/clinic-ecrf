<?php

namespace App\Services\Privacy;

use App\Models\LegalHold;
use App\Models\PrivacyDispositionItem;
use App\Models\PrivacyDispositionPlan;
use App\Models\PrivacyRequest;
use App\Models\RecordRetentionPolicy;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PrivacyDispositionService
{
    public function __construct(private readonly PrivacyDiscoveryService $discovery) {}

    public function createPlan(PrivacyRequest $request, string $decisionEvidenceSha256): PrivacyDispositionPlan
    {
        if ($request->request_type !== 'disposition') {
            throw ValidationException::withMessages(['disposition' => 'A disposition plan requires a disposition request.']);
        }
        if (! preg_match('/^[0-9a-f]{64}$/', $decisionEvidenceSha256)) {
            throw ValidationException::withMessages(['evidence_sha256' => 'Disposition decision evidence must be a SHA-256 hash.']);
        }
        if (PrivacyDispositionPlan::query()->where('privacy_request_id', $request->id)->exists()) {
            throw ValidationException::withMessages(['disposition' => 'This request already has an immutable disposition plan.']);
        }

        $request->loadMissing(['study', 'subject', 'staffUser']);
        $manifest = $request->scope_type === 'subject'
            ? $this->discovery->forSubject($request->subject)
            : $this->discovery->forStaff($request->staffUser, $request->study);
        $classes = $this->recordClasses($manifest['record_groups'] ?? []);
        if ($classes === []) {
            throw ValidationException::withMessages(['disposition' => 'Disposition requires at least one discovered record class.']);
        }

        $now = CarbonImmutable::now('UTC');
        $holds = LegalHold::query()
            ->where('tenant_id', $request->tenant_id)
            ->where('study_id', $request->study_id)
            ->where('status', 'active')
            ->orderBy('id')
            ->get();
        $planUuid = (string) Str::uuid();
        $draftItems = [];
        foreach ($classes as $recordClass => $class) {
            $policy = RecordRetentionPolicy::query()
                ->where('tenant_id', $request->tenant_id)
                ->where('study_id', $request->study_id)
                ->where('record_class', $recordClass)
                ->where('status', 'approved')
                ->whereNotNull('approved_at')
                ->where('approved_at', '<=', $now)
                ->whereNotNull('effective_from')
                ->where('effective_from', '<=', $now)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->first();
            $applicableHolds = $holds->filter(
                fn (LegalHold $hold): bool => $this->holdApplies($hold, $request, $class['record_refs']),
            )->values();
            $draftItems[] = $this->item(
                $planUuid,
                $recordClass,
                $class,
                $policy,
                $applicableHolds,
                $decisionEvidenceSha256,
                $now,
            );
        }
        usort($draftItems, fn (array $left, array $right): int => $left['record_class'] <=> $right['record_class']);
        $policySnapshots = array_values(array_filter(array_map(
            fn (array $item): ?array => $item['policy_snapshot'],
            $draftItems,
        )));
        $policySnapshotSha256 = hash('sha256', CanonicalJson::encode($policySnapshots));
        $snapshot = [
            'contract_version' => 'clinic-privacy-disposition-plan.v1',
            'plan_uuid' => $planUuid,
            'request_uuid' => $request->uuid,
            'scope_type' => $request->scope_type,
            'study_uuid' => $request->study->uuid,
            'subject_uuid' => $request->subject?->uuid,
            'staff_user_uuid' => $request->staffUser?->uuid,
            'discovery_manifest_sha256' => $manifest['manifest_sha256'],
            'decision_evidence_sha256' => $decisionEvidenceSha256,
            'policy_snapshot_sha256' => $policySnapshotSha256,
            'items' => array_map(fn (array $item): array => $this->publicItem($item), $draftItems),
            'physical_delete_performed' => false,
            'executor_authorized' => false,
            'finalized_at' => $now->toIso8601String(),
        ];
        $snapshotSha256 = hash('sha256', CanonicalJson::encode($snapshot));
        $verificationSha256 = hash('sha256', CanonicalJson::encode([
            'contract_version' => 'clinic-privacy-disposition-verification.v1',
            'request_sha256' => $request->request_sha256,
            'discovery_manifest_sha256' => $manifest['manifest_sha256'],
            'policy_snapshot_sha256' => $policySnapshotSha256,
            'snapshot_sha256' => $snapshotSha256,
        ]));

        return DB::transaction(function () use (
            $request,
            $planUuid,
            $manifest,
            $decisionEvidenceSha256,
            $draftItems,
            $snapshot,
            $policySnapshotSha256,
            $snapshotSha256,
            $verificationSha256,
            $now,
        ): PrivacyDispositionPlan {
            $plan = PrivacyDispositionPlan::query()->create([
                'uuid' => $planUuid,
                'privacy_request_id' => $request->id,
                'tenant_id' => $request->tenant_id,
                'study_id' => $request->study_id,
                'state' => 'assembling',
                'expected_item_count' => count($draftItems),
                'discovery_manifest_sha256' => $manifest['manifest_sha256'],
                'decision_evidence_sha256' => $decisionEvidenceSha256,
            ]);
            foreach ($draftItems as $item) {
                PrivacyDispositionItem::query()->create([
                    'uuid' => $item['uuid'],
                    'privacy_disposition_plan_id' => $plan->id,
                    'record_class' => $item['record_class'],
                    'discovered_groups' => $item['discovered_groups'],
                    'record_count' => $item['record_count'],
                    'decision' => $item['decision'],
                    'basis_code' => $item['basis_code'],
                    'record_retention_policy_id' => $item['record_retention_policy_id'],
                    'policy_snapshot' => $item['policy_snapshot'],
                    'legal_hold_uuids' => $item['legal_hold_uuids'],
                    'expires_at' => $item['expires_at'],
                    'evidence_sha256' => $item['evidence_sha256'],
                    'item_sha256' => $item['item_sha256'],
                    'created_at' => $now,
                ]);
            }
            $plan->forceFill([
                'state' => 'finalized',
                'snapshot' => $snapshot,
                'policy_snapshot_sha256' => $policySnapshotSha256,
                'snapshot_sha256' => $snapshotSha256,
                'verification_sha256' => $verificationSha256,
                'finalized_at' => $now,
            ])->save();

            return $plan->fresh('items');
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $groups
     * @return array<string, array{discovered_groups:array<int,array{name:string,count:int}>,record_count:int,record_refs:array<int,string>,retention_anchor:CarbonImmutable}>
     */
    private function recordClasses(array $groups): array
    {
        $classes = [];
        foreach ($groups as $name => $group) {
            if (! is_array($group) || (int) ($group['count'] ?? 0) < 1) {
                continue;
            }
            $recordClass = $this->recordClass((string) $name);
            $classes[$recordClass] ??= [
                'discovered_groups' => [],
                'record_count' => 0,
                'record_refs' => [],
                'retention_anchor' => CarbonImmutable::createFromTimestampUTC(0),
            ];
            $classes[$recordClass]['discovered_groups'][] = [
                'name' => (string) $name,
                'count' => (int) $group['count'],
            ];
            $classes[$recordClass]['record_count'] += (int) $group['count'];
            foreach (($group['records'] ?? []) as $record) {
                if (! is_array($record)) {
                    continue;
                }
                foreach (['record_ref', 'uuid'] as $referenceKey) {
                    if (is_string($record[$referenceKey] ?? null)) {
                        $classes[$recordClass]['record_refs'][] = $record[$referenceKey];
                    }
                }
                $anchor = $this->recordAnchor($record);
                if ($anchor && $anchor->gt($classes[$recordClass]['retention_anchor'])) {
                    $classes[$recordClass]['retention_anchor'] = $anchor;
                }
            }
            usort(
                $classes[$recordClass]['discovered_groups'],
                fn (array $left, array $right): int => $left['name'] <=> $right['name'],
            );
            $classes[$recordClass]['record_refs'] = array_values(array_unique($classes[$recordClass]['record_refs']));
        }
        ksort($classes);

        return $classes;
    }

    private function recordClass(string $group): string
    {
        if (preg_match('/(safety|susar|e2b|pv_|device_incident|mdr_)/', $group)) {
            return 'safety_records';
        }
        if (preg_match('/(integration|inbound|reconciliation|participant_evidence)/', $group)) {
            return 'integration_evidence';
        }
        if (preg_match('/(consent|reconsent|deviation|eligibility|protocol)/', $group)) {
            return 'essential_documents';
        }
        if (preg_match('/(audit|signature|review|query|access_|privacy_request|legal_hold|soft_freeze)/', $group)) {
            return 'audit_evidence';
        }

        return 'clinical_data_archive';
    }

    /** @param array<string, mixed> $record */
    private function recordAnchor(array $record): ?CarbonImmutable
    {
        $latest = null;
        foreach ([
            'completed_at', 'occurred_at', 'recorded_at', 'observed_at', 'received_at',
            'reviewed_at', 'approved_at', 'signed_at', 'created_at', 'updated_at',
            'screened_at', 'enrolled_at', 'withdrawn_at', 'effective_at',
        ] as $key) {
            if (! is_string($record[$key] ?? null) || $record[$key] === '') {
                continue;
            }
            try {
                $parsed = CarbonImmutable::parse($record[$key])->utc();
                if ($latest === null || $parsed->gt($latest)) {
                    $latest = $parsed;
                }
            } catch (Throwable) {
                // An invalid discovery timestamp cannot advance a retention clock.
            }
        }

        return $latest;
    }

    /** @param array<int, string> $recordRefs */
    private function holdApplies(LegalHold $hold, PrivacyRequest $request, array $recordRefs): bool
    {
        return match ($hold->scope_type) {
            'study' => true,
            'subject' => $request->scope_type === 'subject' && $hold->subject_id === $request->subject_id,
            'entity' => is_string($hold->scope_id) && in_array($hold->scope_id, $recordRefs, true),
            default => false,
        };
    }

    /**
     * @param  array{discovered_groups:array<int,array{name:string,count:int}>,record_count:int,record_refs:array<int,string>,retention_anchor:CarbonImmutable}  $class
     * @param  Collection<int, LegalHold>  $holds
     * @return array<string, mixed>
     */
    private function item(
        string $planUuid,
        string $recordClass,
        array $class,
        ?RecordRetentionPolicy $policy,
        Collection $holds,
        string $decisionEvidenceSha256,
        CarbonImmutable $now,
    ): array {
        $policySnapshot = $policy ? [
            'uuid' => $policy->uuid,
            'record_class' => $policy->record_class,
            'retention_years' => $policy->retention_years,
            'disposition_action' => $policy->disposition_action,
            'worm_required' => $policy->worm_required,
            'approved_at' => $policy->approved_at?->utc()->toIso8601String(),
            'effective_from' => $policy->effective_from?->utc()->toIso8601String(),
        ] : null;
        $anchor = $class['retention_anchor']->timestamp > 0
            ? $class['retention_anchor']
            : $now;
        $expiresAt = $policy && $policy->disposition_action !== 'permanent_archive'
            ? $anchor->addYears($policy->retention_years)
            : null;
        if ($holds->isNotEmpty()) {
            [$decision, $basis] = ['block', 'active_scoped_legal_hold'];
        } elseif (! $policy) {
            [$decision, $basis] = ['block', 'missing_effective_exact_record_class_policy'];
        } elseif ($policy->disposition_action === 'permanent_archive') {
            [$decision, $basis] = ['retain', 'effective_policy_permanent_archive'];
        } elseif ($policy->disposition_action === 'review_then_destroy') {
            [$decision, $basis] = $expiresAt?->lte($now)
                ? ['delete', 'effective_policy_retention_expired']
                : ['retain', 'effective_policy_retention_active'];
        } elseif (in_array($policy->disposition_action, ['anonymize', 'review_then_anonymize'], true)) {
            [$decision, $basis] = $expiresAt?->lte($now)
                ? ['anonymize', 'effective_policy_anonymization_due']
                : ['retain', 'effective_policy_retention_active'];
        } else {
            [$decision, $basis] = ['block', 'unsupported_policy_disposition_action'];
        }
        $evidence = [
            'plan_uuid' => $planUuid,
            'record_class' => $recordClass,
            'discovered_groups' => $class['discovered_groups'],
            'record_count' => $class['record_count'],
            'decision' => $decision,
            'basis_code' => $basis,
            'retention_anchor_at' => $anchor->toIso8601String(),
            'expires_at' => $expiresAt?->toIso8601String(),
            'policy_snapshot' => $policySnapshot,
            'legal_hold_uuids' => $holds->pluck('uuid')->sort()->values()->all(),
            'decision_evidence_sha256' => $decisionEvidenceSha256,
            'physical_delete_performed' => false,
        ];
        $itemSha256 = hash('sha256', CanonicalJson::encode($evidence));

        return [
            'uuid' => (string) Str::uuid(),
            'record_class' => $recordClass,
            'discovered_groups' => $class['discovered_groups'],
            'record_count' => $class['record_count'],
            'decision' => $decision,
            'basis_code' => $basis,
            'record_retention_policy_id' => $policy?->id,
            'policy_snapshot' => $policySnapshot,
            'legal_hold_uuids' => $holds->pluck('uuid')->sort()->values()->all(),
            'expires_at' => $expiresAt,
            'evidence_sha256' => hash('sha256', CanonicalJson::encode($evidence)),
            'item_sha256' => $itemSha256,
        ];
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function publicItem(array $item): array
    {
        return [
            'uuid' => $item['uuid'],
            'record_class' => $item['record_class'],
            'discovered_groups' => $item['discovered_groups'],
            'record_count' => $item['record_count'],
            'decision' => $item['decision'],
            'basis_code' => $item['basis_code'],
            'policy_snapshot' => $item['policy_snapshot'],
            'legal_hold_uuids' => $item['legal_hold_uuids'],
            'expires_at' => $item['expires_at']?->toIso8601String(),
            'evidence_sha256' => $item['evidence_sha256'],
            'item_sha256' => $item['item_sha256'],
        ];
    }
}
