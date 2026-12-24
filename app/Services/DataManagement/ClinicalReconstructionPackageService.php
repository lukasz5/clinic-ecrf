<?php

namespace App\Services\DataManagement;

use App\Models\ClinicalReconstructionImport;
use App\Models\Study;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use DomainException;
use Illuminate\Support\Str;

final class ClinicalReconstructionPackageService
{
    public const CONTRACT = 'clinic-reconstruction.v2';

    public function __construct(
        private readonly RegulatedReconstructionDatasetService $datasets,
        private readonly RegulatedEvidenceIndexService $regulatedEvidence,
    ) {}

    /** @return array<string, mixed> */
    public function buildForStudy(Study $study, bool $includeRestricted = false): array
    {
        return $this->envelope($this->datasets->forStudy($study, $includeRestricted));
    }

    /** @return array<string, mixed> */
    public function buildForSubject(Study $study, Subject $subject, bool $includeRestricted = false): array
    {
        return $this->envelope($this->datasets->forSubject($study, $subject, $includeRestricted));
    }

    /**
     * Builds from the repeatable-read snapshot component when present. The
     * fallback resolves the same database scope for callers predating v2.
     *
     * @param  array<string, mixed>  $clinicalData
     * @return array<string, mixed>
     */
    public function buildFromClinicalData(array $clinicalData): array
    {
        $embedded = $clinicalData['regulated_reconstruction']
            ?? $clinicalData['regulated_evidence_index']
            ?? null;
        if (is_array($embedded)
            && ($embedded['contract'] ?? null) === RegulatedReconstructionDatasetService::CONTRACT) {
            return $this->envelope($embedded);
        }

        $studyUuid = $clinicalData['study']['uuid'] ?? null;
        if (! is_string($studyUuid) || ! Str::isUuid($studyUuid)) {
            throw new DomainException('A valid study UUID is required for reconstruction.');
        }
        $study = Study::query()->where('uuid', $studyUuid)->firstOrFail();
        $scope = $clinicalData['export']['scope'] ?? 'study';
        if ($scope !== 'subject') {
            return $this->buildForStudy($study);
        }

        $subjectUuid = $clinicalData['subjects'][0]['uuid'] ?? null;
        if (! is_string($subjectUuid) || ! Str::isUuid($subjectUuid)) {
            throw new DomainException('A valid subject UUID is required for subject reconstruction.');
        }
        $subject = Subject::query()
            ->where('study_id', $study->id)
            ->where('uuid', $subjectUuid)
            ->firstOrFail();

        return $this->buildForSubject($study, $subject);
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array{valid: bool, errors: array<int, string>, package_sha256: string, manifest_sha256: ?string, clinical_writes_performed: false, restore_plan: mixed}
     */
    public function verify(array $package): array
    {
        if (($package['contract'] ?? null) === 'clinic-reconstruction.v1') {
            return $this->verifyV1($package);
        }

        return $this->verifyV2($package);
    }

    /** @param array<string, mixed> $package */
    public function stage(
        Tenant $tenant,
        ?Study $study,
        array $package,
        ?User $actor = null,
    ): ClinicalReconstructionImport {
        $verification = $this->verify($package);
        $isV2 = ($package['contract'] ?? null) === self::CONTRACT;
        $packageStudyUuid = $isV2
            ? ($package['scope']['study_uuid'] ?? null)
            : ($package['payload']['study']['uuid'] ?? null);
        $packageTenantUuid = $isV2
            ? ($package['scope']['tenant_uuid'] ?? null)
            : ($package['payload']['study']['tenant_uuid'] ?? null);
        if ($study !== null && (! is_string($packageStudyUuid) || $packageStudyUuid !== $study->uuid)) {
            $verification['errors'][] = 'Reconstruction package belongs to another target study.';
        }
        if ($study !== null && $study->tenant_id !== $tenant->id) {
            $verification['errors'][] = 'Target study belongs to another tenant.';
        }
        if ($packageTenantUuid !== null && (! is_string($packageTenantUuid) || $packageTenantUuid !== $tenant->uuid)) {
            $verification['errors'][] = 'Reconstruction package belongs to another target tenant.';
        }
        if ($actor !== null && $actor->tenant_id !== $tenant->id) {
            $verification['errors'][] = 'Reconstruction import actor belongs to another tenant.';
        }
        $verification['errors'] = array_values(array_unique($verification['errors']));
        $verification['valid'] = $verification['errors'] === [];
        $verification['clinical_writes_performed'] = false;
        $verification['restore_plan'] = $isV2 ? ($package['restore_plan'] ?? null) : null;

        return ClinicalReconstructionImport::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'study_id' => $study?->id,
            'source_contract' => (string) ($package['contract'] ?? 'unknown'),
            'status' => $verification['valid'] ? 'verified' : 'rejected',
            'package' => $package,
            'package_sha256' => $verification['package_sha256'],
            'manifest_sha256' => $verification['manifest_sha256'] ?? str_repeat('0', 64),
            'verification_result' => $verification,
            'imported_by' => $actor?->id,
            'verified_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $component
     * @return array<string, mixed>
     */
    private function envelope(array $component): array
    {
        $componentHash = hash('sha256', CanonicalJson::encode($component));
        $manifest = [
            'contract' => 'clinic-reconstruction-manifest.v2',
            'dataset_contract' => $component['contract'] ?? null,
            'scope' => $component['scope'] ?? null,
            'datasets_root_sha256' => $component['datasets_root_sha256'] ?? null,
            'objects_root_sha256' => $component['objects_root_sha256'] ?? null,
            'restore_plan_sha256' => $component['restore_plan_sha256'] ?? null,
            'restricted_binding_sha256' => $component['restricted_dataset']['binding_sha256'] ?? null,
            'component_sha256' => $componentHash,
            'dataset_counts' => collect($component['datasets'] ?? [])->map(
                static fn (array $dataset): int => (int) ($dataset['record_count'] ?? 0),
            )->all(),
        ];

        return [
            'contract' => self::CONTRACT,
            'dataset_contract' => $component['contract'],
            'scope' => $component['scope'],
            'datasets' => $component['datasets'],
            'datasets_root_sha256' => $component['datasets_root_sha256'],
            'objects' => $component['objects'],
            'objects_root_sha256' => $component['objects_root_sha256'],
            'restore_plan' => $component['restore_plan'],
            'restore_plan_sha256' => $component['restore_plan_sha256'],
            'restricted_dataset' => $component['restricted_dataset'],
            'selection' => $component['selection'] ?? null,
            'component_sha256' => $componentHash,
            'manifest' => $manifest,
            'manifest_sha256' => hash('sha256', CanonicalJson::encode($manifest)),
        ];
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array{valid: bool, errors: array<int, string>, package_sha256: string, manifest_sha256: ?string, clinical_writes_performed: false, restore_plan: mixed}
     */
    private function verifyV2(array $package): array
    {
        $errors = [];
        if (($package['contract'] ?? null) !== self::CONTRACT) {
            $errors[] = 'Unsupported reconstruction contract.';
        }
        $component = [
            'contract' => $package['dataset_contract'] ?? null,
            'scope' => $package['scope'] ?? null,
            'datasets' => $package['datasets'] ?? null,
            'datasets_root_sha256' => $package['datasets_root_sha256'] ?? null,
            'objects' => $package['objects'] ?? null,
            'objects_root_sha256' => $package['objects_root_sha256'] ?? null,
            'restore_plan' => $package['restore_plan'] ?? null,
            'restore_plan_sha256' => $package['restore_plan_sha256'] ?? null,
            'restricted_dataset' => $package['restricted_dataset'] ?? null,
            'selection' => $package['selection'] ?? null,
        ];
        array_push($errors, ...$this->datasets->verificationErrors($component));

        $restorePlanHash = hash('sha256', CanonicalJson::encode($package['restore_plan'] ?? null));
        if (! is_string($package['restore_plan_sha256'] ?? null)
            || ! hash_equals($restorePlanHash, (string) $package['restore_plan_sha256'])) {
            $errors[] = 'Reconstruction restore plan hash mismatch.';
        }
        $componentHash = hash('sha256', CanonicalJson::encode($component));
        if (! is_string($package['component_sha256'] ?? null)
            || ! hash_equals($componentHash, (string) $package['component_sha256'])) {
            $errors[] = 'Reconstruction component hash mismatch.';
        }

        $manifest = $package['manifest'] ?? null;
        $manifestHash = is_array($manifest)
            ? hash('sha256', CanonicalJson::encode($manifest))
            : null;
        if ($manifestHash === null || ! is_string($package['manifest_sha256'] ?? null)
            || ! hash_equals($manifestHash, (string) $package['manifest_sha256'])) {
            $errors[] = 'Manifest SHA-256 mismatch.';
        }
        if (! is_array($manifest)
            || ($manifest['contract'] ?? null) !== 'clinic-reconstruction-manifest.v2'
            || ($manifest['dataset_contract'] ?? null) !== RegulatedReconstructionDatasetService::CONTRACT
            || ($manifest['scope'] ?? null) !== ($package['scope'] ?? null)
            || ($manifest['datasets_root_sha256'] ?? null) !== ($package['datasets_root_sha256'] ?? null)
            || ($manifest['objects_root_sha256'] ?? null) !== ($package['objects_root_sha256'] ?? null)
            || ($manifest['restore_plan_sha256'] ?? null) !== ($package['restore_plan_sha256'] ?? null)
            || ($manifest['restricted_binding_sha256'] ?? null) !== ($package['restricted_dataset']['binding_sha256'] ?? null)
            || ($manifest['component_sha256'] ?? null) !== $componentHash) {
            $errors[] = 'Manifest does not bind the reconstruction component.';
        }
        $expectedCounts = collect($package['datasets'] ?? [])->map(
            static fn (array $dataset): int => (int) ($dataset['record_count'] ?? 0),
        )->all();
        if (($manifest['dataset_counts'] ?? null) !== $expectedCounts) {
            $errors[] = 'Manifest reconstruction dataset counts mismatch.';
        }

        $scope = $package['scope'] ?? null;
        if (! is_array($scope)
            || ! in_array($scope['type'] ?? null, ['study', 'subject'], true)
            || ! is_string($scope['tenant_uuid'] ?? null)
            || ! Str::isUuid($scope['tenant_uuid'])
            || ! is_string($scope['study_uuid'] ?? null)
            || ! Str::isUuid($scope['study_uuid'])
            || (($scope['type'] ?? null) === 'subject'
                && (! is_string($scope['subject_uuid'] ?? null) || ! Str::isUuid($scope['subject_uuid'])))) {
            $errors[] = 'Invalid reconstruction scope.';
        }

        return [
            'valid' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'package_sha256' => hash('sha256', CanonicalJson::encode($package)),
            'manifest_sha256' => $manifestHash,
            'clinical_writes_performed' => false,
            'restore_plan' => $package['restore_plan'] ?? null,
        ];
    }

    /**
     * Read-only compatibility verifier for already archived v1 packages.
     * New packages are never emitted as v1.
     *
     * @param  array<string, mixed>  $package
     * @return array{valid: bool, errors: array<int, string>, package_sha256: string, manifest_sha256: ?string, clinical_writes_performed: false, restore_plan: null}
     */
    private function verifyV1(array $package): array
    {
        $errors = [];
        $payloadHash = hash('sha256', CanonicalJson::encode($package['payload'] ?? null));
        if (! isset($package['payload_sha256']) || ! hash_equals((string) $package['payload_sha256'], $payloadHash)) {
            $errors[] = 'Payload SHA-256 mismatch.';
        }
        $manifestHash = isset($package['manifest'])
            ? hash('sha256', CanonicalJson::encode($package['manifest']))
            : null;
        if ($manifestHash === null || ! isset($package['manifest_sha256'])
            || ! hash_equals((string) $package['manifest_sha256'], $manifestHash)) {
            $errors[] = 'Manifest SHA-256 mismatch.';
        }
        if (($package['manifest']['payload_sha256'] ?? null) !== $payloadHash) {
            $errors[] = 'Manifest does not bind the payload.';
        }
        if (($package['manifest']['study_uuid'] ?? null) !== ($package['payload']['study']['uuid'] ?? null)) {
            $errors[] = 'Manifest does not bind the study identity.';
        }
        if (($package['manifest']['tenant_uuid'] ?? null) !== ($package['payload']['study']['tenant_uuid'] ?? null)) {
            $errors[] = 'Manifest does not bind the tenant identity.';
        }
        foreach ($package['payload']['subjects'] ?? [] as $subject) {
            foreach ($subject['consents'] ?? [] as $consent) {
                if (isset($consent['document_sha256'])
                    && preg_match('/^[0-9a-f]{64}$/', (string) $consent['document_sha256']) !== 1) {
                    $errors[] = 'Invalid consent document_sha256.';
                }
            }
            foreach ($subject['visits'] ?? [] as $visit) {
                foreach ($visit['forms'] ?? [] as $form) {
                    if (isset($form['data_sha256']) && $form['data_sha256'] !== null
                        && preg_match('/^[0-9a-f]{64}$/', (string) $form['data_sha256']) !== 1) {
                        $errors[] = 'Invalid form data SHA-256.';
                    }
                    foreach ($form['signatures'] ?? [] as $signature) {
                        if (($signature['signature_version'] ?? 1) >= 2
                            && preg_match('/^[0-9a-f]{64}$/', (string) ($signature['signature_sha256'] ?? '')) !== 1) {
                            $errors[] = 'Invalid signature v2 SHA-256.';
                        }
                    }
                }
            }
        }

        $regulatedEvidence = $package['payload']['regulated_evidence_index'] ?? null;
        if (! is_array($regulatedEvidence)) {
            $errors[] = 'Regulated evidence index is missing.';
        } else {
            array_push($errors, ...$this->regulatedEvidence->verificationErrors($regulatedEvidence));
            if (($regulatedEvidence['study_uuid'] ?? null) !== ($package['payload']['study']['uuid'] ?? null)) {
                $errors[] = 'Regulated evidence index belongs to another study.';
            }
            if (($package['manifest']['regulated_evidence_index_sha256'] ?? null)
                !== ($regulatedEvidence['index_sha256'] ?? null)) {
                $errors[] = 'Manifest does not bind the regulated evidence index.';
            }
            if (($package['manifest']['counts']['regulated_evidence_records'] ?? null)
                !== ($regulatedEvidence['total_records'] ?? null)) {
                $errors[] = 'Manifest regulated evidence count mismatch.';
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'package_sha256' => hash('sha256', CanonicalJson::encode($package)),
            'manifest_sha256' => $manifestHash,
            'clinical_writes_performed' => false,
            'restore_plan' => null,
        ];
    }
}
