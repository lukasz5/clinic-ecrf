<?php

namespace App\Services\Privacy;

use App\Models\PrivacyPolicyProcessingRule;
use App\Models\PrivacyPolicyRelease;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PrivacyPolicyService
{
    public function __construct(private readonly AuditTrailService $audit) {}

    /** @param array<string, mixed> $definition */
    public function create(Study $study, array $definition, User $creator, ?Request $request = null): PrivacyPolicyRelease
    {
        $study->loadMissing('tenant');
        $this->assertEligibleMakerChecker($study, $creator);

        return DB::transaction(function () use ($study, $definition, $creator, $request): PrivacyPolicyRelease {
            Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            $version = ((int) PrivacyPolicyRelease::query()->where('study_id', $study->id)->max('version')) + 1;
            $canonical = $this->canonicalDefinition($study, $version, $definition);

            $policy = PrivacyPolicyRelease::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $study->tenant_id,
                'study_id' => $study->id,
                'version' => $version,
                'contract_version' => (string) config('clinic.privacy.contract_version', 'clinic-privacy-ops.v1'),
                'purpose_codes' => $canonical['purpose_codes'],
                'article_6_basis' => $canonical['article_6_basis'],
                'article_9_condition' => $canonical['article_9_condition'],
                'record_classes' => $canonical['record_classes'],
                'recipients' => $canonical['recipients'],
                'transfers' => $canonical['transfers'],
                'definition_sha256' => $this->definitionHash($canonical),
                'status' => 'draft',
                'created_by' => $creator->id,
            ]);
            foreach ($canonical['processing_rules'] as $rule) {
                PrivacyPolicyProcessingRule::query()->create([
                    'privacy_policy_release_id' => $policy->id,
                    ...$rule,
                    'rule_sha256' => hash('sha256', CanonicalJson::encode($rule)),
                ]);
            }

            $this->audit->record($study->tenant, $study, $creator, 'privacy.policy.created', $policy, [
                'policy_uuid' => $policy->uuid,
                'version' => $policy->version,
                'definition_sha256' => $policy->definition_sha256,
            ], 'Versioned privacy policy draft created', $request);

            return $policy->load('processingRules');
        }, 3);
    }

    public function approve(
        PrivacyPolicyRelease $policy,
        User $approver,
        string $password,
        ?CarbonImmutable $effectiveAt = null,
        ?Request $request = null,
    ): PrivacyPolicyRelease {
        $policy->loadMissing(['study.tenant', 'creator']);
        $this->assertEligibleMakerChecker($policy->study, $approver);
        if ($policy->status !== 'draft' || $policy->created_by === $approver->id) {
            throw ValidationException::withMessages(['approval' => 'Privacy policy approval requires an independent approver.']);
        }
        if (! Hash::check($password, $approver->password)) {
            throw ValidationException::withMessages(['password' => 'The approval credential is invalid.']);
        }

        return DB::transaction(function () use ($policy, $approver, $effectiveAt, $request): PrivacyPolicyRelease {
            $locked = PrivacyPolicyRelease::query()->whereKey($policy->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['approval' => 'Privacy policy release is not awaiting approval.']);
            }
            if (! $locked->processingRules()->exists()) {
                throw ValidationException::withMessages(['approval' => 'Privacy policy has no canonical per-purpose processing rules.']);
            }
            $this->assertRuleIntegrity($locked);
            $approvedAt = CarbonImmutable::now('UTC');
            $effective = ($effectiveAt ?? $approvedAt)->utc();
            if ($effective->lt($approvedAt->startOfDay()->subDay())) {
                throw ValidationException::withMessages(['effective_at' => 'Privacy policy cannot be backdated outside the controlled approval window.']);
            }
            $locked->forceFill([
                'status' => 'approved',
                'approved_by' => $approver->id,
                'approved_at' => $approvedAt,
                'effective_at' => $effective,
            ])->save();

            $this->audit->record($locked->study->tenant, $locked->study, $approver, 'privacy.policy.approved', $locked, [
                'policy_uuid' => $locked->uuid,
                'version' => $locked->version,
                'definition_sha256' => $locked->definition_sha256,
                'effective_at' => $effective->toIso8601String(),
            ], 'Privacy policy independently approved', $request);

            return $locked->fresh();
        }, 3);
    }

    public function activeFor(Study $study, ?CarbonImmutable $at = null): ?PrivacyPolicyRelease
    {
        $at ??= CarbonImmutable::now('UTC');

        return PrivacyPolicyRelease::query()
            ->where('study_id', $study->id)
            ->where('status', 'approved')
            ->where('effective_at', '<=', $at)
            ->orderByDesc('version')
            ->first();
    }

    public function assertAllows(
        PrivacyPolicyRelease $policy,
        string $purpose,
        string $recordClass,
        ?string $recipient = null,
        ?string $transfer = null,
    ): PrivacyPolicyProcessingRule {
        $rule = $policy->processingRules()->where('purpose_code', $purpose)->first();
        if (! $rule
            || ! in_array($recordClass, $rule->record_classes ?? [], true)
            || ($recipient !== null && ! in_array($recipient, $rule->recipients ?? [], true))
            || ($transfer !== null && ! in_array($transfer, $rule->transfers ?? [], true))) {
            throw ValidationException::withMessages([
                'privacy_policy' => 'The approved policy does not authorize the exact purpose, record class, recipient and transfer tuple.',
            ]);
        }

        return $rule;
    }

    /** @return array<string, mixed> */
    private function canonicalDefinition(Study $study, int $version, array $definition): array
    {
        $normalize = static fn (mixed $value): array => collect(is_array($value) ? $value : [])
            ->filter(fn ($item): bool => is_string($item) && trim($item) !== '')
            ->map(fn (string $item): string => trim($item))
            ->unique()->sort()->values()->all();

        $article6 = ['consent', 'contract', 'legal_obligation', 'vital_interests', 'public_task', 'legitimate_interests'];
        $article9 = ['explicit_consent', 'employment_social_security', 'vital_interests', 'not_for_profit',
            'manifestly_public', 'legal_claims', 'substantial_public_interest', 'health_social_care',
            'public_health', 'research_statistics'];
        $rawRules = is_array($definition['processing_rules'] ?? null)
            ? $definition['processing_rules']
            : collect($normalize($definition['purpose_codes'] ?? []))->map(fn (string $purpose): array => [
                'purpose_code' => $purpose,
                'article_6_basis' => $definition['article_6_basis'] ?? null,
                'article_9_condition' => $definition['article_9_condition'] ?? null,
                'record_classes' => $definition['record_classes'] ?? [],
                'recipients' => $definition['recipients'] ?? [],
                'transfers' => $definition['transfers'] ?? [],
            ])->all();
        $rules = collect($rawRules)->map(function (mixed $value) use ($normalize, $article6, $article9): array {
            if (! is_array($value)) {
                throw ValidationException::withMessages(['processing_rules' => 'Each processing rule must be an object.']);
            }
            $rule = [
                'purpose_code' => trim((string) ($value['purpose_code'] ?? '')),
                'article_6_basis' => trim((string) ($value['article_6_basis'] ?? '')),
                'article_9_condition' => trim((string) ($value['article_9_condition'] ?? '')),
                'record_classes' => $normalize($value['record_classes'] ?? []),
                'recipients' => $normalize($value['recipients'] ?? []),
                'transfers' => $normalize($value['transfers'] ?? []),
            ];
            if (! preg_match('/^[a-z0-9_.:-]{2,120}$/', $rule['purpose_code'])
                || $rule['record_classes'] === []
                || ! in_array($rule['article_6_basis'], $article6, true)
                || ! in_array($rule['article_9_condition'], $article9, true)) {
                throw ValidationException::withMessages([
                    'processing_rules' => 'Every purpose needs controlled Article 6/9 bases and at least one record class.',
                ]);
            }

            return $rule;
        })->sortBy('purpose_code')->values();
        if ($rules->isEmpty() || $rules->pluck('purpose_code')->unique()->count() !== $rules->count()) {
            throw ValidationException::withMessages(['processing_rules' => 'Purpose codes must be present and unique within a policy.']);
        }
        $first = $rules->first();

        return [
            'contract_version' => (string) config('clinic.privacy.contract_version', 'clinic-privacy-ops.v1'),
            'study_uuid' => $study->uuid,
            'version' => $version,
            'processing_rules' => $rules->all(),
            // Flattened fields are compatibility projections only. Authorization
            // always resolves one immutable rule by purpose.
            'purpose_codes' => $rules->pluck('purpose_code')->all(),
            'article_6_basis' => $first['article_6_basis'],
            'article_9_condition' => $first['article_9_condition'],
            'record_classes' => $rules->flatMap(fn (array $rule): array => $rule['record_classes'])->unique()->sort()->values()->all(),
            'recipients' => $rules->flatMap(fn (array $rule): array => $rule['recipients'])->unique()->sort()->values()->all(),
            'transfers' => $rules->flatMap(fn (array $rule): array => $rule['transfers'])->unique()->sort()->values()->all(),
        ];
    }

    private function assertEligibleMakerChecker(Study $study, User $user): void
    {
        if ($user->tenant_id !== $study->tenant_id) {
            throw ValidationException::withMessages(['authorization' => 'Privacy policy maker/checker must belong to the study tenant.']);
        }

        $eligible = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $user->id)
            ->whereNull('study_site_id')
            ->where('is_active', true)
            ->whereIn('role', ['sponsor_admin', 'data_manager'])
            ->get()
            ->contains(fn (StudyMembership $membership): bool => $membership->hasCurrentTraining() && $membership->hasCurrentAccessReview());
        if (! $eligible) {
            throw ValidationException::withMessages([
                'authorization' => 'Privacy policy maker/checker requires a current trained, access-reviewed global sponsor-admin or data-manager delegation.',
            ]);
        }
    }

    private function definitionHash(array $canonical): string
    {
        return hash('sha256', CanonicalJson::encode([
            'contract_version' => $canonical['contract_version'],
            'study_uuid' => $canonical['study_uuid'],
            'version' => $canonical['version'],
            'processing_rules' => $canonical['processing_rules'],
        ]));
    }

    private function assertRuleIntegrity(PrivacyPolicyRelease $policy): void
    {
        $policy->loadMissing(['study', 'processingRules']);
        $rules = $policy->processingRules->map(fn (PrivacyPolicyProcessingRule $rule): array => [
            'purpose_code' => $rule->purpose_code,
            'article_6_basis' => $rule->article_6_basis,
            'article_9_condition' => $rule->article_9_condition,
            'record_classes' => collect($rule->record_classes ?? [])->sort()->values()->all(),
            'recipients' => collect($rule->recipients ?? [])->sort()->values()->all(),
            'transfers' => collect($rule->transfers ?? [])->sort()->values()->all(),
        ])->sortBy('purpose_code')->values();
        $ruleHashesValid = $policy->processingRules->every(function (PrivacyPolicyProcessingRule $stored) use ($rules): bool {
            $canonical = $rules->firstWhere('purpose_code', $stored->purpose_code);

            return is_array($canonical)
                && hash_equals($stored->rule_sha256, hash('sha256', CanonicalJson::encode($canonical)));
        });
        $document = [
            'contract_version' => $policy->contract_version,
            'study_uuid' => $policy->study->uuid,
            'version' => $policy->version,
            'processing_rules' => $rules->all(),
        ];
        $derivedPurposes = $rules->pluck('purpose_code')->all();
        if (! $ruleHashesValid
            || $rules->isEmpty()
            || $rules->pluck('purpose_code')->unique()->count() !== $rules->count()
            || $derivedPurposes !== collect($policy->purpose_codes ?? [])->sort()->values()->all()
            || ! hash_equals($policy->definition_sha256, hash('sha256', CanonicalJson::encode($document)))) {
            throw ValidationException::withMessages([
                'approval' => 'Canonical processing-rule coverage or cryptographic hashes do not match the policy release.',
            ]);
        }
    }
}
