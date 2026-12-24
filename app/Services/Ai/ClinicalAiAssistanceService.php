<?php

namespace App\Services\Ai;

use App\Enums\SubjectProcessingPurpose;
use App\Jobs\RunClinicalAiDraft;
use App\Models\AiReviewCase;
use App\Models\AiReviewEvent;
use App\Models\AiUseCaseRelease;
use App\Models\Study;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ClinicalAccessService;
use App\Services\Privacy\PrivacyProcessingGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ClinicalAiAssistanceService
{
    private const SUBJECT_DERIVED_SOURCES = [
        'validation_finding',
        'rule_finding',
        'coding_assignment',
        'site_metrics',
        'study_metrics',
    ];

    private const INPUT_MATRIX = [
        'protocol_to_crf_draft' => [
            'ability' => 'form.manage',
            'classifications' => ['protocol_metadata'],
            'sources' => ['protocol_release'],
        ],
        'form_lint' => [
            'ability' => 'form.manage',
            'classifications' => ['crf_metadata'],
            'sources' => ['crf_form'],
        ],
        'edit_check_draft' => [
            'ability' => 'form.manage',
            'classifications' => ['crf_metadata'],
            'sources' => ['crf_form', 'study_build'],
        ],
        'query_draft' => [
            'ability' => 'query.manage',
            'classifications' => ['deidentified_issue_context'],
            'sources' => ['validation_finding', 'rule_finding'],
        ],
        'coding_suggestion' => [
            'ability' => 'coding.manage',
            'classifications' => ['terminology_candidate'],
            'sources' => ['coding_assignment'],
        ],
        'anomaly_triage' => [
            'ability' => 'query.manage',
            'classifications' => ['aggregate_metrics'],
            'sources' => ['site_metrics', 'study_metrics'],
        ],
    ];

    public function __construct(
        private readonly ClinicalAccessService $access,
        private readonly ClinicalAiDlpGuard $dlp,
        private readonly ClinicalAiBrokerClient $broker,
        private readonly AuditTrailService $audit,
        private readonly PrivacyProcessingGuard $privacy,
    ) {}

    public function createRelease(Study $study, User $actor, array $data): AiUseCaseRelease
    {
        $this->access->assertStudy($actor, $study, 'study.manage');
        $useCase = (string) ($data['use_case'] ?? '');
        $policy = self::INPUT_MATRIX[$useCase] ?? null;
        if (! $policy || ! in_array($useCase, config('clinic.ai.allowed_use_cases', []), true)) {
            throw ValidationException::withMessages(['use_case' => 'Przypadek użycia AI nie jest dozwolony w Clinic.']);
        }
        if (($data['provider'] ?? null) !== config('clinic.ai.broker_provider')) {
            throw ValidationException::withMessages(['provider' => 'Release AI musi wskazywać zatwierdzonego brokera Clinic.']);
        }
        $classifications = $this->validatedSubset(
            $data['allowed_input_classifications'] ?? [],
            $policy['classifications'],
            'allowed_input_classifications',
        );
        $sourceTypes = $this->validatedSubset(
            $data['allowed_source_types'] ?? [],
            $policy['sources'],
            'allowed_source_types',
        );

        return DB::transaction(function () use ($study, $actor, $data, $useCase, $classifications, $sourceTypes): AiUseCaseRelease {
            // Serialize release version allocation on the study row. PostgreSQL
            // rejects aggregate SELECTs combined with FOR UPDATE.
            Study::query()->whereKey($study->id)->lockForUpdate()->firstOrFail();
            if (AiUseCaseRelease::query()
                ->where('tenant_id', $study->tenant_id)
                ->where('scope_key', $study->uuid)
                ->where('use_case', $useCase)
                ->where('status', 'draft')
                ->exists()) {
                throw ValidationException::withMessages([
                    'release' => 'Istnieje już wersja robocza release AI dla tego przypadku użycia.',
                ]);
            }
            $version = (int) AiUseCaseRelease::query()
                ->where('tenant_id', $study->tenant_id)
                ->where('scope_key', $study->uuid)
                ->where('use_case', $useCase)
                ->max('version') + 1;
            $release = AiUseCaseRelease::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $study->tenant_id,
                'study_id' => $study->id,
                'scope_key' => $study->uuid,
                'use_case' => $useCase,
                'version' => $version,
                'status' => 'draft',
                'intended_purpose' => $data['intended_purpose'],
                'provider' => $data['provider'],
                'model' => $data['model'],
                'model_version' => $data['model_version'],
                'prompt_template_sha256' => strtolower($data['prompt_template_sha256']),
                'validation_dataset_sha256' => strtolower($data['validation_dataset_sha256']),
                'allowed_input_classifications' => $classifications,
                'allowed_source_types' => $sourceTypes,
                'policy_snapshot' => [
                    'contract' => 'clinic-ai-policy.v1',
                    'allow_raw_clinical_data' => false,
                    'human_review_required' => true,
                    'independent_review_required' => true,
                    'autonomous_mutations' => false,
                    'autonomous_regulatory_submission' => false,
                    'dlp_scanner_version' => 'clinic-ai-dlp.v2',
                ],
                'created_by' => $actor->id,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'ai.release.created', $release, [
                'use_case' => $useCase, 'version' => $version,
                'prompt_template_sha256' => $release->prompt_template_sha256,
                'validation_dataset_sha256' => $release->validation_dataset_sha256,
            ], 'Draft governed AI use-case release');

            return $release;
        }, 3);
    }

    public function approveRelease(AiUseCaseRelease $release, User $actor, string $password): AiUseCaseRelease
    {
        $release->loadMissing('study.tenant');
        $this->access->assertStudy($actor, $release->study, 'study.manage');
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Ponowne uwierzytelnienie nie powiodło się.']);
        }
        if ($release->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Release AI wymaga niezależnego zatwierdzenia.']);
        }

        return DB::transaction(function () use ($release, $actor): AiUseCaseRelease {
            $locked = AiUseCaseRelease::query()->lockForUpdate()->findOrFail($release->id);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Tylko draft release AI może zostać zatwierdzony.']);
            }
            AiUseCaseRelease::query()
                ->where('tenant_id', $locked->tenant_id)
                ->where('scope_key', $locked->scope_key)
                ->where('use_case', $locked->use_case)
                ->where('status', 'approved')
                ->lockForUpdate()
                ->get()
                ->each(fn (AiUseCaseRelease $current) => $current->update(['status' => 'superseded']));
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now('UTC')]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ai.release.approved', $locked, [
                'use_case' => $locked->use_case, 'version' => $locked->version,
            ], 'Independent governed AI use-case approval');

            return $locked->fresh();
        }, 3);
    }

    public function suspendRelease(AiUseCaseRelease $release, User $actor, string $reason): AiUseCaseRelease
    {
        $release->loadMissing('study.tenant');
        $this->access->assertStudy($actor, $release->study, 'study.manage');

        return DB::transaction(function () use ($release, $actor, $reason): AiUseCaseRelease {
            $locked = AiUseCaseRelease::query()->lockForUpdate()->findOrFail($release->id);
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Kill switch może zawiesić wyłącznie aktywny release AI.']);
            }
            $locked->update([
                'status' => 'suspended', 'suspended_by' => $actor->id,
                'suspended_at' => now('UTC'), 'suspension_reason' => $reason,
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ai.release.suspended', $locked, [
                'use_case' => $locked->use_case, 'version' => $locked->version,
            ], $reason);

            return $locked->fresh();
        }, 3);
    }

    public function requestDraft(Study $study, User $actor, array $data): AiReviewCase
    {
        if (! (bool) config('clinic.ai.enabled')) {
            throw ValidationException::withMessages(['ai' => 'Warstwa AI jest wyłączona globalnym kill switchem.']);
        }
        $useCase = (string) ($data['use_case'] ?? '');
        $matrix = self::INPUT_MATRIX[$useCase] ?? null;
        if (! $matrix) {
            throw ValidationException::withMessages(['use_case' => 'Przypadek użycia AI jest zabroniony.']);
        }
        $this->access->assertStudy($actor, $study, $matrix['ability']);
        $this->privacy->assertStudyPurposeAllowed(
            $study,
            (string) config('clinic.privacy.ai_purpose_prefix', 'clinical_ai_assistance').'.'.$useCase,
            (string) config('clinic.privacy.ai_record_class', 'ai_assistance'),
            (string) config('clinic.privacy.ai_recipient_code', 'clinical_ai_broker'),
            (string) config('clinic.privacy.ai_transfer_code', 'approved_ai_region'),
        );
        $release = AiUseCaseRelease::query()
            ->where('tenant_id', $study->tenant_id)
            ->where('study_id', $study->id)
            ->where('use_case', $useCase)
            ->where('status', 'approved')
            ->latest('version')
            ->first();
        if (! $release) {
            throw ValidationException::withMessages(['release' => 'Brak zatwierdzonego release AI dla tego przypadku użycia.']);
        }
        $classification = (string) ($data['input_classification'] ?? '');
        $sourceType = (string) ($data['source_type'] ?? '');
        if (! in_array($classification, $release->allowed_input_classifications, true)
            || ! in_array($sourceType, $release->allowed_source_types, true)) {
            throw ValidationException::withMessages(['input_classification' => 'Klasyfikacja lub źródło nie należą do zatwierdzonego release AI.']);
        }
        $this->assertAiSubjectProcessingAllowed($study, $sourceType);
        $input = $data['input_payload'] ?? null;
        if (! is_array($input)) {
            throw ValidationException::withMessages(['input_payload' => 'Wejście AI musi być obiektem JSON.']);
        }
        $dlp = $this->dlp->inspect($classification, $input, (bool) ($data['contains_direct_identifiers'] ?? true));
        $inputSha = hash('sha256', CanonicalJson::encode($input));
        $promptSha = hash('sha256', $release->prompt_template_sha256."\n".$inputSha);

        $case = DB::transaction(function () use ($study, $actor, $data, $release, $useCase, $sourceType, $classification, $input, $dlp, $inputSha, $promptSha): AiReviewCase {
            $case = AiReviewCase::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $study->tenant_id,
                'study_id' => $study->id,
                'ai_use_case_release_id' => $release->id,
                'use_case' => $useCase,
                'status' => 'queued',
                'source_type' => $sourceType,
                'source_id' => hash('sha256', (string) $data['source_id']),
                'input_sha256' => $inputSha,
                'input_classification' => $classification,
                'input_manifest' => $input,
                'dlp_summary' => $dlp,
                'risk_level' => 'advisory',
                'provider' => $release->provider,
                'model' => $release->model.'@'.$release->model_version,
                'prompt_sha256' => $promptSha,
                'abstained' => false,
                'lifecycle_version' => 1,
                'requested_by' => $actor->id,
                'requested_at' => now('UTC'),
            ]);
            $this->event($case, 'requested', $actor, [
                'input_sha256' => $inputSha, 'prompt_sha256' => $promptSha,
                'release_uuid' => $release->uuid, 'dlp_summary' => $dlp,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'ai.case.requested', $case, [
                'use_case' => $useCase, 'release_uuid' => $release->uuid,
                'input_sha256' => $inputSha, 'direct_identifiers_detected' => false,
            ], 'Governed AI draft requested; no clinical mutation');

            return $case;
        }, 3);

        RunClinicalAiDraft::dispatch($case->id)->afterCommit();

        return $case;
    }

    public function generate(AiReviewCase $case): AiReviewCase
    {
        $case = DB::transaction(function () use ($case): AiReviewCase {
            $locked = AiReviewCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($locked->status !== 'queued') {
                throw new RuntimeException('AI case is not queued.');
            }
            $locked->update(['status' => 'processing', 'lifecycle_version' => $locked->lifecycle_version + 1]);
            $this->event($locked, 'processing_started', null, []);

            return $locked->fresh(['release', 'study.tenant']);
        }, 3);

        try {
            if ($case->release->status !== 'approved' || ! (bool) config('clinic.ai.enabled')) {
                throw new RuntimeException('AI release or global kill switch is not active.');
            }
            $this->assertAiSubjectProcessingAllowed($case->study, $case->source_type);
            $this->privacy->assertStudyPurposeAllowed(
                $case->study,
                (string) config('clinic.privacy.ai_purpose_prefix', 'clinical_ai_assistance').'.'.$case->use_case,
                (string) config('clinic.privacy.ai_record_class', 'ai_assistance'),
                (string) config('clinic.privacy.ai_recipient_code', 'clinical_ai_broker'),
                (string) config('clinic.privacy.ai_transfer_code', 'approved_ai_region'),
            );
            $result = $this->broker->generate($case, $case->release);
            $outputDlp = $this->dlp->inspect('ai_output', $result['findings'], false);

            return DB::transaction(function () use ($case, $result, $outputDlp): AiReviewCase {
                $locked = AiReviewCase::query()->lockForUpdate()->findOrFail($case->id);
                if ($locked->status !== 'processing') {
                    throw new RuntimeException('AI case is no longer processing.');
                }
                $release = AiUseCaseRelease::query()->lockForUpdate()->findOrFail($locked->ai_use_case_release_id);
                if ($release->status !== 'approved' || ! (bool) config('clinic.ai.enabled')) {
                    throw new RuntimeException('AI release or global kill switch changed during generation.');
                }
                $locked->loadMissing('study');
                $this->assertAiSubjectProcessingAllowed($locked->study, $locked->source_type);
                $outputSha = hash('sha256', CanonicalJson::encode($result['findings']));
                $locked->update([
                    'status' => 'pending_review',
                    'findings' => $result['findings'],
                    'output_sha256' => $outputSha,
                    'confidence' => $result['confidence'],
                    'abstained' => $result['abstained'],
                    'provider_request_sha256' => $result['provider_request_sha256'],
                    'input_tokens' => $result['input_tokens'],
                    'output_tokens' => $result['output_tokens'],
                    'latency_ms' => $result['latency_ms'],
                    'generated_at' => now('UTC'),
                    'lifecycle_version' => $locked->lifecycle_version + 1,
                ]);
                $this->event($locked, 'draft_generated', null, [
                    'output_sha256' => $outputSha, 'confidence' => $result['confidence'],
                    'abstained' => $result['abstained'], 'output_dlp_summary' => $outputDlp,
                ]);
                $this->audit->record($locked->study->tenant, $locked->study, null, 'ai.case.draft_generated', $locked, [
                    'output_sha256' => $outputSha, 'human_review_required' => true,
                    'autonomous_mutation' => false,
                ], 'Signed AI broker draft received');

                return $locked->fresh();
            }, 3);
        } catch (Throwable $exception) {
            $this->fail($case, $this->safeErrorCode($exception));
            throw $exception;
        }
    }

    public function review(AiReviewCase $case, User $actor, string $decision, string $reason): AiReviewCase
    {
        $case->loadMissing('study.tenant', 'release');
        $this->assertAiSubjectProcessingAllowed($case->study, $case->source_type);
        $ability = self::INPUT_MATRIX[$case->use_case]['ability'] ?? 'study.manage';
        $this->access->assertStudy($actor, $case->study, $ability);
        if ($case->requested_by === $actor->id) {
            throw ValidationException::withMessages(['review' => 'Draft AI wymaga niezależnej decyzji człowieka.']);
        }
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Nieobsługiwana decyzja review AI.']);
        }

        return DB::transaction(function () use ($case, $actor, $decision, $reason): AiReviewCase {
            $locked = AiReviewCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($locked->status !== 'pending_review') {
                throw ValidationException::withMessages(['status' => 'Tylko oczekujący draft AI może zostać oceniony.']);
            }
            $reviewedAt = CarbonImmutable::now('UTC');
            $decisionPayload = [
                'case_uuid' => $locked->uuid, 'output_sha256' => $locked->output_sha256,
                'decision' => $decision, 'reason' => $reason, 'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt->toIso8601String(),
            ];
            $locked->update([
                'status' => $decision,
                'decision' => $decision,
                'decision_reason' => $reason,
                'decision_sha256' => hash('sha256', CanonicalJson::encode($decisionPayload)),
                'reviewed_by' => $actor->id,
                'reviewed_at' => $reviewedAt,
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $this->event($locked, 'human_'.$decision, $actor, [
                'decision_sha256' => $locked->decision_sha256,
                'output_sha256' => $locked->output_sha256,
            ]);
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'ai.case.'.$decision, $locked, [
                'output_sha256' => $locked->output_sha256,
                'decision_sha256' => $locked->decision_sha256,
                'clinical_mutation' => false,
            ], $reason);

            return $locked->fresh();
        }, 3);
    }

    private function fail(AiReviewCase $case, string $code): void
    {
        DB::transaction(function () use ($case, $code): void {
            $locked = AiReviewCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($locked->status !== 'processing') {
                return;
            }
            $locked->update([
                'status' => 'failed', 'failed_at' => now('UTC'), 'error_code' => $code,
                'lifecycle_version' => $locked->lifecycle_version + 1,
            ]);
            $this->event($locked, 'generation_failed', null, ['error_code' => $code]);
        }, 3);
    }

    private function assertAiSubjectProcessingAllowed(Study $study, string $sourceType): void
    {
        if (! in_array($sourceType, self::SUBJECT_DERIVED_SOURCES, true)) {
            return;
        }

        // The current AI contract intentionally stores only a one-way source
        // digest. Until a verified per-subject binding exists, a subject-derived
        // request cannot prove a narrower scope and therefore fails closed for
        // the whole study when any Article 18 restriction is active.
        $this->privacy->assertStudySubjectProcessingAllowed(
            $study,
            SubjectProcessingPurpose::ClinicalAiAssistance,
        );
    }

    private function event(AiReviewCase $case, string $type, ?User $actor, array $payload): AiReviewEvent
    {
        $occurredAt = CarbonImmutable::now('UTC');
        $previous = AiReviewEvent::query()
            ->where('ai_review_case_id', $case->id)
            ->lockForUpdate()
            ->latest('id')
            ->first();
        $hashPayload = [
            'case_uuid' => $case->uuid, 'event_type' => $type, 'actor_id' => $actor?->id,
            'payload' => $payload, 'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.u\Z'),
            'previous_hash' => $previous?->event_hash,
        ];

        return AiReviewEvent::query()->create([
            'uuid' => (string) Str::uuid(), 'ai_review_case_id' => $case->id,
            'event_type' => $type, 'actor_id' => $actor?->id, 'payload' => $payload,
            'occurred_at' => $occurredAt, 'previous_hash' => $previous?->event_hash,
            'event_hash' => hash('sha256', CanonicalJson::encode($hashPayload)),
        ]);
    }

    private function validatedSubset(array $requested, array $allowed, string $field): array
    {
        $values = array_values(array_unique(array_filter($requested, 'is_string')));
        if ($values === [] || array_diff($values, $allowed) !== []) {
            throw ValidationException::withMessages([$field => 'Zakres release AI wykracza poza systemową macierz bezpieczeństwa.']);
        }

        return $values;
    }

    private function safeErrorCode(Throwable $exception): string
    {
        return match (true) {
            str_contains(strtolower($exception->getMessage()), 'signature') => 'broker_signature_invalid',
            str_contains(strtolower($exception->getMessage()), 'contract') => 'broker_contract_invalid',
            str_contains(strtolower($exception->getMessage()), 'kill switch') => 'kill_switch_active',
            default => 'broker_generation_failed',
        };
    }
}
