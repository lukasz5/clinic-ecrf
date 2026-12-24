<?php

namespace App\Services\Regulated;

use App\Models\RegulatedArtifact;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedPlanJurisdiction;
use App\Models\RegulatedPlanVersion;
use App\Models\RegulatedStudyProfile;
use App\Models\RegulatedSubmission;
use App\Models\RegulatedSubmissionArtifact;
use App\Models\RegulatedSubmissionReceipt;
use App\Models\Study;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class DeviceRegulatoryEvidenceService
{
    public const PLAN_TYPES = ['cip', 'psp'];

    public const ENDPOINT_ROLES = ['primary', 'secondary', 'exploratory', 'safety'];

    public const ENDPOINT_DOMAINS = ['safety', 'performance', 'analytical_performance', 'clinical_performance'];

    public const ARTIFACT_TYPES = [
        'plan_document', 'investigator_brochure', 'ifu', 'application_form',
        'safety_report', 'ethics_opinion', 'authority_correspondence', 'other',
    ];

    public const SUBMISSION_TYPES = [
        'initial_application', 'substantial_modification', 'safety_initial',
        'safety_followup', 'end_notification', 'final_report', 'other',
    ];

    public const RECEIPT_TYPES = ['delivery_evidence', 'acceptance', 'rejection'];

    private const PATHWAYS = [
        'cip' => ['mdr_article_62', 'mdr_article_74_1', 'national_other'],
        'psp' => ['ivdr_article_57', 'ivdr_article_58_1', 'ivdr_article_58_2', 'ivdr_article_70', 'national_other'],
    ];

    private const MAX_CANONICAL_BYTES = 1_000_000;

    private const MAX_ARTIFACT_BYTES = 10_485_760;

    public function __construct(
        private readonly RegulatedAccessService $access,
        private readonly AuditTrailService $audit,
    ) {}

    public function createPlan(Study $study, User $actor, array $data, Request $request): RegulatedPlanVersion
    {
        $this->access->assertProfileManager($actor, $study);
        $profile = $this->activeProfile($study, $data['plan_type']);
        $definitionHash = $this->planHash(
            $data['plan_type'],
            $data['reference_code'],
            $data['title'],
            $data['definition'],
        );

        return DB::transaction(function () use ($study, $actor, $data, $request, $profile, $definitionHash): RegulatedPlanVersion {
            $lockedStudy = Study::query()->with('tenant')->lockForUpdate()->findOrFail($study->id);
            $lockedProfile = RegulatedStudyProfile::query()->lockForUpdate()->findOrFail($profile->id);
            $this->assertProfileSupports($lockedProfile, $data['plan_type']);

            $plans = RegulatedPlanVersion::query()
                ->where('study_id', $lockedStudy->id)
                ->where('plan_type', $data['plan_type'])
                ->lockForUpdate()
                ->get();
            if ($plans->contains('status', 'draft')) {
                throw ValidationException::withMessages([
                    'plan_type' => 'Dla tego typu istnieje już wersja robocza oczekująca na niezależną akceptację.',
                ]);
            }

            $plan = RegulatedPlanVersion::query()->create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $lockedStudy->id,
                'regulated_study_profile_id' => $lockedProfile->id,
                'version' => ((int) $plans->max('version')) + 1,
                'plan_type' => $data['plan_type'],
                'reference_code' => $data['reference_code'],
                'title' => $data['title'],
                'definition' => $data['definition'],
                'definition_sha256' => $definitionHash,
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            $this->audit->record($lockedStudy->tenant, $lockedStudy, $actor, 'device_regulatory.plan_created', $plan, [
                'plan_uuid' => $plan->uuid,
                'plan_type' => $plan->plan_type,
                'version' => $plan->version,
                'profile_version' => $lockedProfile->version,
                'definition_sha256' => $definitionHash,
            ], 'CIP/PSP version drafted; content requires independent human approval', $request);

            return $plan;
        }, 3);
    }

    public function addEndpoint(RegulatedPlanVersion $plan, User $actor, array $data, Request $request): RegulatedPlanEndpoint
    {
        $study = $this->authorizedPlanStudy($plan, $actor);
        $this->assertDraft($plan);
        $this->assertEndpointDomain($plan->plan_type, $data['endpoint_domain']);
        $document = [
            'endpoint_code' => $data['endpoint_code'],
            'endpoint_role' => $data['endpoint_role'],
            'endpoint_domain' => $data['endpoint_domain'],
            'unit' => $data['unit'] ?? null,
            'definition' => $data['definition'],
        ];
        $definitionHash = $this->canonicalHash($document);

        return DB::transaction(function () use ($plan, $actor, $data, $request, $study, $definitionHash): RegulatedPlanEndpoint {
            $locked = RegulatedPlanVersion::query()->lockForUpdate()->findOrFail($plan->id);
            $this->assertDraft($locked);
            $endpoint = RegulatedPlanEndpoint::query()->create([
                'uuid' => (string) Str::uuid(),
                'plan_version_id' => $locked->id,
                'study_id' => $locked->study_id,
                'endpoint_code' => $data['endpoint_code'],
                'endpoint_role' => $data['endpoint_role'],
                'endpoint_domain' => $data['endpoint_domain'],
                'unit' => $data['unit'] ?? null,
                'definition' => $data['definition'],
                'definition_sha256' => $definitionHash,
                'created_by' => $actor->id,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.endpoint_added', $endpoint, [
                'plan_uuid' => $locked->uuid,
                'endpoint_code' => $endpoint->endpoint_code,
                'endpoint_role' => $endpoint->endpoint_role,
                'endpoint_domain' => $endpoint->endpoint_domain,
                'definition_sha256' => $definitionHash,
            ], 'Version-bound CIP/PSP endpoint definition recorded', $request);

            return $endpoint;
        }, 3);
    }

    public function addJurisdiction(RegulatedPlanVersion $plan, User $actor, array $data, Request $request): RegulatedPlanJurisdiction
    {
        $study = $this->authorizedPlanStudy($plan, $actor);
        $this->assertDraft($plan);
        if (! in_array($data['regulatory_pathway'], self::PATHWAYS[$plan->plan_type] ?? [], true)) {
            throw ValidationException::withMessages([
                'regulatory_pathway' => 'Ścieżka regulacyjna nie odpowiada typowi CIP/PSP. Wybór wymaga oceny regulatory.',
            ]);
        }
        $countryCode = Str::upper($data['country_code']);
        $document = [
            'country_code' => $countryCode,
            'authority_name' => $data['authority_name'],
            'authority_identifier' => $data['authority_identifier'] ?? null,
            'regulatory_pathway' => $data['regulatory_pathway'],
            'ethics_required' => (bool) $data['ethics_required'],
            'requirements' => $data['requirements'],
        ];
        $requirementsHash = $this->canonicalHash($document);

        return DB::transaction(function () use ($plan, $actor, $data, $request, $study, $countryCode, $requirementsHash): RegulatedPlanJurisdiction {
            $locked = RegulatedPlanVersion::query()->lockForUpdate()->findOrFail($plan->id);
            $this->assertDraft($locked);
            $jurisdiction = RegulatedPlanJurisdiction::query()->create([
                'uuid' => (string) Str::uuid(),
                'plan_version_id' => $locked->id,
                'study_id' => $locked->study_id,
                'country_code' => $countryCode,
                'authority_name' => $data['authority_name'],
                'authority_identifier' => $data['authority_identifier'] ?? null,
                'regulatory_pathway' => $data['regulatory_pathway'],
                'ethics_required' => (bool) $data['ethics_required'],
                'requirements' => $data['requirements'],
                'requirements_sha256' => $requirementsHash,
                'created_by' => $actor->id,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.jurisdiction_added', $jurisdiction, [
                'plan_uuid' => $locked->uuid,
                'country_code' => $countryCode,
                'authority_name' => $jurisdiction->authority_name,
                'regulatory_pathway' => $jurisdiction->regulatory_pathway,
                'requirements_sha256' => $requirementsHash,
            ], 'Country pathway recorded as human-approved configuration, not legal automation', $request);

            return $jurisdiction;
        }, 3);
    }

    public function storeArtifact(RegulatedPlanVersion $plan, User $actor, array $data, Request $request): RegulatedArtifact
    {
        $study = $this->authorizedPlanStudy($plan, $actor);
        if ($plan->status === 'superseded') {
            throw ValidationException::withMessages(['status' => 'Nie można dodawać dowodów do zastąpionej wersji planu.']);
        }

        $content = base64_decode($data['content_base64'], true);
        if (! is_string($content) || $content === '') {
            throw ValidationException::withMessages(['content_base64' => 'Artefakt musi zawierać niepustą treść base64.']);
        }
        if (strlen($content) > self::MAX_ARTIFACT_BYTES) {
            throw ValidationException::withMessages(['content_base64' => 'Artefakt przekracza limit 10 MiB.']);
        }
        $contentHash = hash('sha256', $content);
        if (! hash_equals(Str::lower($data['content_sha256']), $contentHash)) {
            throw ValidationException::withMessages(['content_sha256' => 'SHA-256 artefaktu nie odpowiada przekazanej treści.']);
        }

        $disk = (string) config('filesystems.default', 'local');
        $storagePath = sprintf(
            'device-regulatory/%s/%s/%s',
            $study->uuid,
            substr($contentHash, 0, 2),
            $contentHash,
        );
        if (Storage::disk($disk)->exists($storagePath)) {
            $stored = Storage::disk($disk)->get($storagePath);
            if (! is_string($stored) || ! hash_equals($contentHash, hash('sha256', $stored))) {
                throw new RuntimeException('Content-addressed artifact storage failed its integrity check.');
            }
        } elseif (! Storage::disk($disk)->put($storagePath, $content)) {
            throw new RuntimeException('The private content-addressed artifact could not be stored.');
        }

        $recordedAt = CarbonImmutable::now('UTC');
        $manifest = [
            'plan_uuid' => $plan->uuid,
            'plan_definition_sha256' => $plan->definition_sha256,
            'artifact_type' => $data['artifact_type'],
            'original_name' => $data['original_name'],
            'media_type' => $data['media_type'],
            'content_bytes' => strlen($content),
            'content_sha256' => $contentHash,
            'content_address' => 'sha256:'.$contentHash,
            'recorded_at' => $recordedAt->format('Y-m-d\TH:i:s\Z'),
        ];
        $manifestHash = $this->canonicalHash($manifest);

        return DB::transaction(function () use ($plan, $actor, $data, $request, $study, $disk, $storagePath, $content, $contentHash, $recordedAt, $manifest, $manifestHash): RegulatedArtifact {
            $locked = RegulatedPlanVersion::query()->lockForUpdate()->findOrFail($plan->id);
            if ($locked->status === 'superseded') {
                throw ValidationException::withMessages(['status' => 'Nie można dodawać dowodów do zastąpionej wersji planu.']);
            }
            if (RegulatedArtifact::query()->where('plan_version_id', $locked->id)->where('content_sha256', $contentHash)->exists()) {
                throw ValidationException::withMessages(['content_sha256' => 'Ta treść jest już zarejestrowana dla wersji planu.']);
            }
            $artifact = RegulatedArtifact::query()->create([
                'uuid' => (string) Str::uuid(),
                'plan_version_id' => $locked->id,
                'study_id' => $locked->study_id,
                'artifact_type' => $data['artifact_type'],
                'original_name' => $data['original_name'],
                'media_type' => $data['media_type'],
                'content_bytes' => strlen($content),
                'content_sha256' => $contentHash,
                'content_address' => 'sha256:'.$contentHash,
                'storage_disk' => $disk,
                'storage_path' => $storagePath,
                'manifest' => $manifest,
                'manifest_sha256' => $manifestHash,
                'recorded_by' => $actor->id,
                'recorded_at' => $recordedAt,
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.artifact_recorded', $artifact, [
                'plan_uuid' => $locked->uuid,
                'artifact_uuid' => $artifact->uuid,
                'artifact_type' => $artifact->artifact_type,
                'content_address' => $artifact->content_address,
                'content_bytes' => $artifact->content_bytes,
                'manifest_sha256' => $manifestHash,
            ], 'Content-addressed private evidence artifact recorded', $request);

            return $artifact;
        }, 3);
    }

    public function approvePlan(RegulatedPlanVersion $plan, User $actor, Request $request): RegulatedPlanVersion
    {
        $study = $this->authorizedPlanStudy($plan, $actor);
        if ($plan->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Plan CIP/PSP wymaga innej osoby zatwierdzającej.']);
        }

        return DB::transaction(function () use ($plan, $actor, $request, $study): RegulatedPlanVersion {
            $plans = RegulatedPlanVersion::query()
                ->where('study_id', $plan->study_id)
                ->where('plan_type', $plan->plan_type)
                ->lockForUpdate()
                ->get();
            $locked = $plans->firstWhere('id', $plan->id);
            if (! $locked || $locked->status !== 'draft' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Plan nie oczekuje na niezależną akceptację.']);
            }
            $this->assertLinkedProfileIsActive($locked);
            $locked->loadMissing(['endpoints', 'jurisdictions', 'artifacts']);
            if (! $locked->endpoints->contains('endpoint_role', 'primary')) {
                throw ValidationException::withMessages(['endpoints' => 'Akceptacja wymaga co najmniej jednego głównego endpointu.']);
            }
            if ($locked->jurisdictions->isEmpty()) {
                throw ValidationException::withMessages(['jurisdictions' => 'Akceptacja wymaga co najmniej jednej skonfigurowanej jurysdykcji.']);
            }
            if (! $locked->artifacts->contains('artifact_type', 'plan_document')) {
                throw ValidationException::withMessages(['artifacts' => 'Akceptacja wymaga content-addressed artefaktu plan_document.']);
            }
            $expected = $this->planHash(
                $locked->plan_type,
                $locked->reference_code,
                $locked->title,
                $locked->definition,
            );
            if (! hash_equals($locked->definition_sha256, $expected)) {
                throw ValidationException::withMessages(['definition_sha256' => 'Integralność definicji planu nie została potwierdzona.']);
            }

            $previous = $plans->firstWhere('status', 'approved');
            if ($previous) {
                $previous->update([
                    'status' => 'superseded',
                    'superseded_by_id' => $locked->id,
                    'superseded_at' => now(),
                ]);
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.plan_approved', $locked, [
                'plan_uuid' => $locked->uuid,
                'plan_type' => $locked->plan_type,
                'version' => $locked->version,
                'definition_sha256' => $locked->definition_sha256,
                'endpoint_count' => $locked->endpoints->count(),
                'jurisdiction_count' => $locked->jurisdictions->count(),
                'superseded_plan_uuid' => $previous?->uuid,
            ], 'Independent technical approval; regulatory and study validation remain external gates', $request);

            return $locked->fresh();
        }, 3);
    }

    public function createSubmission(RegulatedPlanVersion $plan, User $actor, array $data, Request $request): RegulatedSubmission
    {
        $study = $this->authorizedPlanStudy($plan, $actor);
        if ($plan->status !== 'approved') {
            throw ValidationException::withMessages(['status' => 'Pakiet można utworzyć wyłącznie dla zatwierdzonej wersji CIP/PSP.']);
        }
        $this->assertLinkedProfileIsActive($plan);

        return DB::transaction(function () use ($plan, $actor, $data, $request, $study): RegulatedSubmission {
            $locked = RegulatedPlanVersion::query()->lockForUpdate()->findOrFail($plan->id);
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Wersja planu nie jest już aktywnym zatwierdzonym planem.']);
            }
            $jurisdiction = RegulatedPlanJurisdiction::query()
                ->where('plan_version_id', $locked->id)
                ->where('study_id', $locked->study_id)
                ->lockForUpdate()
                ->findOrFail($data['jurisdiction_id']);
            $artifactIds = collect($data['artifact_ids'])->map(fn ($id): int => (int) $id)->unique()->values();
            $artifacts = RegulatedArtifact::query()
                ->where('plan_version_id', $locked->id)
                ->where('study_id', $locked->study_id)
                ->whereIn('id', $artifactIds)
                ->orderBy('content_sha256')
                ->get();
            if ($artifacts->count() !== $artifactIds->count()) {
                throw ValidationException::withMessages(['artifact_ids' => 'Każdy artefakt pakietu musi należeć do tej samej wersji planu i badania.']);
            }

            $sequence = ((int) RegulatedSubmission::query()
                ->where('jurisdiction_id', $jurisdiction->id)
                ->where('submission_type', $data['submission_type'])
                ->max('sequence')) + 1;
            $manifest = $this->submissionManifest($locked, $jurisdiction, $data['submission_type'], $artifacts);
            $packageHash = $this->canonicalHash($manifest);
            $submissionNumber = sprintf(
                '%s-%s-%s-v%d-%03d',
                Str::upper($locked->plan_type),
                $jurisdiction->country_code,
                Str::upper(Str::replace('_', '-', $data['submission_type'])),
                $locked->version,
                $sequence,
            );
            $submission = RegulatedSubmission::query()->create([
                'uuid' => (string) Str::uuid(),
                'plan_version_id' => $locked->id,
                'jurisdiction_id' => $jurisdiction->id,
                'study_id' => $locked->study_id,
                'sequence' => $sequence,
                'submission_number' => $submissionNumber,
                'submission_type' => $data['submission_type'],
                'channel' => 'manual_evidence',
                'package_manifest' => $manifest,
                'package_sha256' => $packageHash,
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            foreach ($artifacts->values() as $index => $artifact) {
                RegulatedSubmissionArtifact::query()->create([
                    'submission_id' => $submission->id,
                    'artifact_id' => $artifact->id,
                    'plan_version_id' => $locked->id,
                    'study_id' => $locked->study_id,
                    'sequence' => $index + 1,
                    'purpose' => $artifact->artifact_type,
                ]);
            }
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.submission_drafted', $submission, [
                'submission_uuid' => $submission->uuid,
                'submission_number' => $submissionNumber,
                'plan_uuid' => $locked->uuid,
                'jurisdiction_uuid' => $jurisdiction->uuid,
                'package_sha256' => $packageHash,
                'artifact_count' => $artifacts->count(),
                'channel' => 'manual_evidence',
                'official_transmission_performed' => false,
            ], 'Manual authority evidence package drafted; no EUDAMED/NCA transmission', $request);

            return $submission->load('artifacts');
        }, 3);
    }

    public function approveSubmission(RegulatedSubmission $submission, User $actor, Request $request): RegulatedSubmission
    {
        $study = $this->authorizedSubmissionStudy($submission, $actor);
        if ($submission->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Pakiet wymaga innej osoby zatwierdzającej.']);
        }

        return DB::transaction(function () use ($submission, $actor, $request, $study): RegulatedSubmission {
            $locked = RegulatedSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->status !== 'draft' || $locked->created_by === $actor->id) {
                throw ValidationException::withMessages(['approval' => 'Pakiet nie oczekuje na niezależną akceptację.']);
            }
            $this->assertLinkedProfileIsActive($locked->plan);
            if ($locked->artifacts()->count() === 0) {
                throw ValidationException::withMessages(['artifacts' => 'Pakiet bez artefaktów nie może zostać zatwierdzony.']);
            }
            $expected = $this->canonicalHash($locked->package_manifest);
            if (! hash_equals($locked->package_sha256, $expected)) {
                throw ValidationException::withMessages(['package_sha256' => 'Integralność manifestu pakietu nie została potwierdzona.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.submission_approved', $locked, [
                'submission_uuid' => $locked->uuid,
                'package_sha256' => $locked->package_sha256,
                'channel' => $locked->channel,
                'official_transmission_performed' => false,
            ], 'Independent package approval for manual evidence workflow', $request);

            return $locked->fresh();
        }, 3);
    }

    public function recordManualSubmission(RegulatedSubmission $submission, User $actor, array $data, Request $request): RegulatedSubmission
    {
        $study = $this->authorizedSubmissionStudy($submission, $actor);
        $submittedAt = CarbonImmutable::parse($data['submitted_at'])->utc();
        if ($submittedAt->isFuture()) {
            throw ValidationException::withMessages(['submitted_at' => 'Czas udokumentowanej czynności nie może być w przyszłości.']);
        }

        return DB::transaction(function () use ($submission, $actor, $data, $request, $study, $submittedAt): RegulatedSubmission {
            $locked = RegulatedSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->status !== 'approved' || $locked->channel !== 'manual_evidence') {
                throw ValidationException::withMessages(['status' => 'Wyłącznie zatwierdzony pakiet manual_evidence może zostać oznaczony jako ręcznie złożony.']);
            }
            $this->assertLinkedProfileIsActive($locked->plan);
            $locked->update([
                'status' => 'submitted',
                'submitted_by' => $actor->id,
                'submitted_at' => $submittedAt,
                'authority_reference' => $data['authority_reference'],
            ]);
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.manual_submission_recorded', $locked, [
                'submission_uuid' => $locked->uuid,
                'package_sha256' => $locked->package_sha256,
                'authority_reference_sha256' => hash('sha256', $data['authority_reference']),
                'submitted_at' => $submittedAt->toIso8601String(),
                'channel' => 'manual_evidence',
                'official_transmission_performed' => false,
            ], 'Operator recorded external manual activity; system did not transmit to an authority', $request);

            return $locked->fresh();
        }, 3);
    }

    public function recordReceipt(RegulatedSubmission $submission, User $actor, array $data, Request $request): RegulatedSubmissionReceipt
    {
        $study = $this->authorizedSubmissionStudy($submission, $actor);
        $receivedAt = CarbonImmutable::parse($data['received_at'])->utc();
        if ($receivedAt->isFuture()) {
            throw ValidationException::withMessages(['received_at' => 'Czas receipt nie może być w przyszłości.']);
        }

        return DB::transaction(function () use ($submission, $actor, $data, $request, $study, $receivedAt): RegulatedSubmissionReceipt {
            $locked = RegulatedSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($locked->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Receipt można dodać wyłącznie do ręcznie złożonego, nierozstrzygniętego pakietu.']);
            }
            if ($locked->submitted_at === null || $receivedAt->lt($locked->submitted_at)) {
                throw ValidationException::withMessages(['received_at' => 'Receipt nie może poprzedzać udokumentowanego złożenia pakietu.']);
            }
            $artifact = RegulatedArtifact::query()
                ->where('plan_version_id', $locked->plan_version_id)
                ->where('study_id', $locked->study_id)
                ->findOrFail($data['artifact_id']);
            if ($artifact->artifact_type !== 'authority_correspondence') {
                throw ValidationException::withMessages(['artifact_id' => 'Receipt wymaga artefaktu authority_correspondence z tego samego planu.']);
            }
            $sequence = ((int) RegulatedSubmissionReceipt::query()
                ->where('submission_id', $locked->id)
                ->max('sequence')) + 1;
            $payloadHash = $this->canonicalHash($data['payload']);
            $uuid = (string) Str::uuid();
            $receiptDocument = [
                'uuid' => $uuid,
                'submission_uuid' => $locked->uuid,
                'package_sha256' => $locked->package_sha256,
                'receipt_type' => $data['receipt_type'],
                'sequence' => $sequence,
                'authority_reference' => $data['authority_reference'],
                'received_at' => $receivedAt->format('Y-m-d\TH:i:s\Z'),
                'artifact_uuid' => $artifact->uuid,
                'artifact_content_sha256' => $artifact->content_sha256,
                'payload_sha256' => $payloadHash,
            ];
            $receipt = RegulatedSubmissionReceipt::query()->create([
                'uuid' => $uuid,
                'submission_id' => $locked->id,
                'artifact_id' => $artifact->id,
                'plan_version_id' => $locked->plan_version_id,
                'study_id' => $locked->study_id,
                'sequence' => $sequence,
                'receipt_type' => $data['receipt_type'],
                'authority_reference' => $data['authority_reference'],
                'received_at' => $receivedAt,
                'payload' => $data['payload'],
                'payload_sha256' => $payloadHash,
                'receipt_sha256' => $this->canonicalHash($receiptDocument),
                'recorded_by' => $actor->id,
            ]);
            if ($receipt->receipt_type === 'acceptance') {
                $locked->update(['status' => 'accepted']);
            } elseif ($receipt->receipt_type === 'rejection') {
                $locked->update(['status' => 'rejected']);
            }
            $this->audit->record($study->tenant, $study, $actor, 'device_regulatory.receipt_recorded', $receipt, [
                'submission_uuid' => $locked->uuid,
                'receipt_uuid' => $receipt->uuid,
                'receipt_type' => $receipt->receipt_type,
                'receipt_sha256' => $receipt->receipt_sha256,
                'artifact_content_sha256' => $artifact->content_sha256,
                'submission_status' => $locked->fresh()->status,
                'channel' => 'manual_evidence',
            ], 'External authority evidence recorded; authenticity remains subject to qualified process validation', $request);

            return $receipt;
        }, 3);
    }

    private function authorizedPlanStudy(RegulatedPlanVersion $plan, User $actor): Study
    {
        $plan->loadMissing('study.tenant', 'profile');
        $this->access->assertProfileManager($actor, $plan->study);
        abort_unless($plan->profile?->study_id === $plan->study_id, 404);

        return $plan->study;
    }

    private function authorizedSubmissionStudy(RegulatedSubmission $submission, User $actor): Study
    {
        $submission->loadMissing('plan.study.tenant');
        abort_unless($submission->plan?->study_id === $submission->study_id, 404);
        $this->access->assertProfileManager($actor, $submission->plan->study);

        return $submission->plan->study;
    }

    private function activeProfile(Study $study, string $planType): RegulatedStudyProfile
    {
        $profile = RegulatedStudyProfile::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->latest('version')
            ->first();
        if (! $profile) {
            throw ValidationException::withMessages(['regulated_profile' => 'CIP/PSP wymaga aktywnego profilu C, D albo MIXED.']);
        }
        $this->assertProfileSupports($profile, $planType);

        return $profile;
    }

    private function assertLinkedProfileIsActive(RegulatedPlanVersion $plan): void
    {
        $profile = RegulatedStudyProfile::query()
            ->whereKey($plan->regulated_study_profile_id)
            ->where('study_id', $plan->study_id)
            ->where('status', 'active')
            ->first();
        if (! $profile) {
            throw ValidationException::withMessages([
                'regulated_profile' => 'Plan jest związany z nieaktywną wersją profilu; wymaga nowej wersji i ponownej akceptacji.',
            ]);
        }
        $this->assertProfileSupports($profile, $plan->plan_type);
    }

    private function assertProfileSupports(RegulatedStudyProfile $profile, string $planType): void
    {
        $expectedProfile = $planType === 'cip' ? 'C' : 'D';
        $feature = $planType === 'cip' ? 'mdr' : 'ivdr';
        if ($profile->status !== 'active'
            || ! in_array($profile->profile_code, [$expectedProfile, 'MIXED'], true)
            || (($profile->features[$feature] ?? false) !== true)) {
            throw ValidationException::withMessages([
                'regulated_profile' => strtoupper($planType).' wymaga aktywnego profilu '.$expectedProfile.' albo MIXED z funkcją '.$feature.'.',
            ]);
        }
    }

    private function assertDraft(RegulatedPlanVersion $plan): void
    {
        if ($plan->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Strukturę endpointów i jurysdykcji można zmieniać wyłącznie przez nową wersję roboczą.']);
        }
    }

    private function assertEndpointDomain(string $planType, string $domain): void
    {
        $allowed = $planType === 'cip'
            ? ['safety', 'performance']
            : ['safety', 'analytical_performance', 'clinical_performance'];
        if (! in_array($domain, $allowed, true)) {
            throw ValidationException::withMessages(['endpoint_domain' => 'Domena endpointu nie odpowiada typowi CIP/PSP.']);
        }
    }

    private function planHash(string $planType, string $referenceCode, string $title, array $definition): string
    {
        return $this->canonicalHash([
            'plan_type' => $planType,
            'reference_code' => $referenceCode,
            'title' => $title,
            'definition' => $definition,
        ]);
    }

    private function canonicalHash(array $document): string
    {
        $canonical = CanonicalJson::encode($document);
        if (strlen($canonical) > self::MAX_CANONICAL_BYTES) {
            throw ValidationException::withMessages(['payload' => 'Kanoniczny dokument przekracza limit 1 MB.']);
        }

        return hash('sha256', $canonical);
    }

    private function submissionManifest(
        RegulatedPlanVersion $plan,
        RegulatedPlanJurisdiction $jurisdiction,
        string $submissionType,
        Collection $artifacts,
    ): array {
        return [
            'plan_uuid' => $plan->uuid,
            'plan_type' => $plan->plan_type,
            'plan_version' => $plan->version,
            'plan_definition_sha256' => $plan->definition_sha256,
            'jurisdiction_uuid' => $jurisdiction->uuid,
            'country_code' => $jurisdiction->country_code,
            'authority_name' => $jurisdiction->authority_name,
            'regulatory_pathway' => $jurisdiction->regulatory_pathway,
            'requirements_sha256' => $jurisdiction->requirements_sha256,
            'submission_type' => $submissionType,
            'channel' => 'manual_evidence',
            'official_transmission_performed' => false,
            'artifacts' => $artifacts->map(fn (RegulatedArtifact $artifact): array => [
                'uuid' => $artifact->uuid,
                'artifact_type' => $artifact->artifact_type,
                'content_address' => $artifact->content_address,
                'content_sha256' => $artifact->content_sha256,
                'manifest_sha256' => $artifact->manifest_sha256,
            ])->values()->all(),
        ];
    }
}
