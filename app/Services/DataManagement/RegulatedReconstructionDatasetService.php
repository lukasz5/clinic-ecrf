<?php

namespace App\Services\DataManagement;

use App\Models\AiReviewCase;
use App\Models\AiReviewEvent;
use App\Models\AiUseCaseRelease;
use App\Models\ArchiveCheckpoint;
use App\Models\BlindBreakRequest;
use App\Models\ClinicalIntegration;
use App\Models\ClinicalMappingVersion;
use App\Models\ClinicalReconciliationItem;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\CrfFormExpectation;
use App\Models\CrfFormExpectationEvent;
use App\Models\CrfFormInstance;
use App\Models\CrfRepeatingGroupRow;
use App\Models\CrfRuleExecution;
use App\Models\CrfSignature;
use App\Models\CrfSignatureInvalidation;
use App\Models\CrfUnlockRequest;
use App\Models\DataQuery;
use App\Models\DataReviewMark;
use App\Models\DeviceAccountabilityEntry;
use App\Models\DeviceIncident;
use App\Models\E2bOutbox;
use App\Models\E2bReceipt;
use App\Models\E2bTransmission;
use App\Models\EligibilityAssessment;
use App\Models\EmergencyUnblindDisclosure;
use App\Models\EmergencyUnblindReview;
use App\Models\ImpAccountabilityEntry;
use App\Models\ImpBatch;
use App\Models\ImpProduct;
use App\Models\ImpReconciliation;
use App\Models\ImpShipment;
use App\Models\ImpSupplyEvent;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use App\Models\MedicalCodingAssignment;
use App\Models\MonitoringCapaAction;
use App\Models\MonitoringFinding;
use App\Models\MonitoringFindingEvent;
use App\Models\MonitoringPlanRelease;
use App\Models\MonitoringRiskSnapshot;
use App\Models\ParticipantEvidenceEnvelope;
use App\Models\PerformanceResult;
use App\Models\ProtocolAmendment;
use App\Models\ProtocolDeviation;
use App\Models\PvReconciliation;
use App\Models\PvReconciliationItem;
use App\Models\PvReconciliationRun;
use App\Models\QueryEvent;
use App\Models\ReconsentTask;
use App\Models\RecordRetentionPolicy;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedAccessGrantEvent;
use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedArtifact;
use App\Models\RegulatedAssay;
use App\Models\RegulatedDevice;
use App\Models\RegulatedDeviceUnit;
use App\Models\RegulatedDeviceUnitEvent;
use App\Models\RegulatedExecutionRelease;
use App\Models\RegulatedIvdrAnalysisPopulation;
use App\Models\RegulatedIvdrAnalysisSnapshot;
use App\Models\RegulatedIvdrResultSource;
use App\Models\RegulatedLabQcDecision;
use App\Models\RegulatedLabQcResult;
use App\Models\RegulatedLabRun;
use App\Models\RegulatedMdrCapa;
use App\Models\RegulatedMdrCapaAction;
use App\Models\RegulatedMdrCapaEffectivenessReview;
use App\Models\RegulatedMdrReportabilitySnapshot;
use App\Models\RegulatedMdrSafetyVersion;
use App\Models\RegulatedPlanEndpoint;
use App\Models\RegulatedPlanJurisdiction;
use App\Models\RegulatedPlanVersion;
use App\Models\RegulatedReportingPackage;
use App\Models\RegulatedSafetyAssessment;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyCaseVersion;
use App\Models\RegulatedSafetyFollowup;
use App\Models\RegulatedSafetyMedicalReview;
use App\Models\RegulatedSpecimen;
use App\Models\RegulatedSpecimenVolumeEvent;
use App\Models\RegulatedStudyProfile;
use App\Models\RegulatedSubmission;
use App\Models\RegulatedSubmissionArtifact;
use App\Models\RegulatedSubmissionReceipt;
use App\Models\RegulatoryClockEvent;
use App\Models\RegulatoryNotification;
use App\Models\RegulatorySubmissionReceipt;
use App\Models\RtmsDesign;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\RtmsSchedule;
use App\Models\RtmsScheduleSlot;
use App\Models\SafetyEvent;
use App\Models\SoftFreeze;
use App\Models\SpecimenCustodyEvent;
use App\Models\Study;
use App\Models\StudyArchiveRequest;
use App\Models\StudyBuildActivation;
use App\Models\StudyBuildConsentRequirement;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectConsent;
use App\Models\SubjectProcessingRestriction;
use App\Models\SubjectVisit;
use App\Models\SusarSnapshot;
use App\Models\VisitTemplate;
use App\Services\Audit\CanonicalJson;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonSerializable;

/**
 * Portable, content-complete reconstruction datasets for regulated clinical data.
 *
 * The registry is intentionally explicit. Database identifiers never cross the
 * package boundary: relationships are serialized as UUID references and tables
 * without their own UUID receive a deterministic content-derived UUID.
 */
final class RegulatedReconstructionDatasetService
{
    public const CONTRACT = 'clinic-reconstruction-datasets.v2';

    /** @var array<string, list<string>> */
    private array $columns = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $foreignKeys = [];

    /** @var array<string, array<int, string>> */
    private array $externalUuidMaps = [];

    /** @var array<string, array{model: class-string<Model>, table: string, profile: string}>|null */
    private ?array $registryCache = null;

    /**
     * @return array<string, mixed>
     */
    public function forStudy(Study $study, bool $includeRestricted = false): array
    {
        return $this->build($study, null, $includeRestricted);
    }

    /**
     * @return array<string, mixed>
     */
    public function forSubject(Study $study, Subject $subject, bool $includeRestricted = false): array
    {
        if ($subject->study_id !== $study->id) {
            throw new DomainException('The reconstruction subject belongs to another study.');
        }

        return $this->build($study, $subject, $includeRestricted);
    }

    /**
     * The restricted dataset may only be introduced with a dedicated KMS
     * envelope implementation and a separately authorized export path. A
     * boolean flag can never silently downgrade this boundary to APP_KEY or
     * plaintext protection.
     */
    public function assertRestrictedExportAvailable(): never
    {
        throw new DomainException(
            'Unblinded reconstruction export is unavailable: a dedicated KMS envelope exporter and rtms.unblinded.export authorization are required.',
        );
    }

    /**
     * @param  array<string, mixed>  $component
     * @return list<string>
     */
    public function verificationErrors(array $component): array
    {
        $errors = [];
        if (($component['contract'] ?? null) !== self::CONTRACT) {
            $errors[] = 'Unsupported reconstruction dataset contract.';

            return $errors;
        }

        $expectedKeys = array_keys($this->registry());
        $datasets = $component['datasets'] ?? null;
        if (! is_array($datasets) || array_keys($datasets) !== $expectedKeys) {
            $errors[] = 'Reconstruction dataset registry is incomplete or out of order.';

            return $errors;
        }

        $objectErrors = $this->verifyObjects($component['objects'] ?? null);
        array_push($errors, ...$objectErrors);
        $objects = is_array($component['objects'] ?? null) ? $component['objects'] : [];

        $collectionRoots = [];
        foreach ($this->registry() as $resource => $descriptor) {
            $dataset = $datasets[$resource] ?? null;
            if (! is_array($dataset)) {
                $errors[] = "Missing reconstruction dataset {$resource}.";

                continue;
            }
            if (($dataset['resource'] ?? null) !== $resource
                || ($dataset['profile'] ?? null) !== $descriptor['profile']
                || ($dataset['schema_version'] ?? null) !== 1
                || ($dataset['required'] ?? null) !== true) {
                $errors[] = "Invalid reconstruction dataset declaration for {$resource}.";
            }
            if (($dataset['depends_on'] ?? null) !== $this->dependencies($descriptor['table'])) {
                $errors[] = "Invalid reconstruction dependency declaration for {$resource}.";
            }

            $records = $dataset['records'] ?? null;
            if (! is_array($records) || ! array_is_list($records)) {
                $errors[] = "Invalid reconstruction records for {$resource}.";

                continue;
            }
            if (($dataset['record_count'] ?? null) !== count($records)) {
                $errors[] = "Reconstruction record count mismatch for {$resource}.";
            }

            $recordHashes = [];
            $previousSortKey = null;
            foreach ($records as $record) {
                if (! is_array($record)) {
                    $errors[] = "Invalid reconstruction record shape for {$resource}.";

                    continue;
                }
                $hash = $record['record_sha256'] ?? null;
                $base = $record;
                unset($base['record_sha256']);
                $computed = hash('sha256', CanonicalJson::encode($base));
                if (! is_string($hash) || ! hash_equals($computed, $hash)) {
                    $errors[] = "Reconstruction record hash mismatch for {$resource}.";
                }
                if (($record['resource'] ?? null) !== $resource
                    || ! $this->isUuid($record['uuid'] ?? null)
                    || ! is_array($record['refs'] ?? null)
                    || ! is_array($record['state'] ?? null)
                    || ! is_array($record['payload'] ?? null)
                    || ! is_array($record['object_refs'] ?? null)) {
                    $errors[] = "Invalid reconstruction record contract for {$resource}.";
                }
                foreach (($record['refs'] ?? []) as $reference) {
                    if ($reference !== null && ! $this->isUuid($reference)) {
                        $errors[] = "Non-UUID reconstruction reference for {$resource}.";
                    }
                }
                foreach (($record['object_refs'] ?? []) as $objectRef) {
                    $sha = is_array($objectRef) ? ($objectRef['sha256'] ?? null) : null;
                    if (! is_string($sha) || ! isset($objects[$sha])) {
                        $errors[] = "Missing reconstruction object for {$resource}.";
                    }
                }
                if ($this->containsForbiddenKey($base)) {
                    $errors[] = "Forbidden identity, secret, or unblinding field in {$resource}.";
                }
                $sortKey = ($record['uuid'] ?? '').':'.($hash ?? '');
                if ($previousSortKey !== null && strcmp($previousSortKey, $sortKey) > 0) {
                    $errors[] = "Non-deterministic reconstruction record order for {$resource}.";
                }
                $previousSortKey = $sortKey;
                $recordHashes[] = $hash;
            }

            $recordsHash = hash('sha256', CanonicalJson::encode($recordHashes));
            if (! is_string($dataset['records_sha256'] ?? null)
                || ! hash_equals($recordsHash, (string) $dataset['records_sha256'])) {
                $errors[] = "Reconstruction records root mismatch for {$resource}.";
            }
            $collectionHash = $dataset['collection_sha256'] ?? null;
            $collectionBase = $dataset;
            unset($collectionBase['collection_sha256']);
            $computedCollectionHash = hash('sha256', CanonicalJson::encode($collectionBase));
            if (! is_string($collectionHash) || ! hash_equals($computedCollectionHash, $collectionHash)) {
                $errors[] = "Reconstruction collection hash mismatch for {$resource}.";
            }
            $collectionRoots[$resource] = $collectionHash;
        }

        $datasetsRoot = hash('sha256', CanonicalJson::encode($collectionRoots));
        if (! is_string($component['datasets_root_sha256'] ?? null)
            || ! hash_equals($datasetsRoot, (string) $component['datasets_root_sha256'])) {
            $errors[] = 'Reconstruction datasets root mismatch.';
        }

        $objectsRoot = hash('sha256', CanonicalJson::encode(array_keys($objects)));
        if (! is_string($component['objects_root_sha256'] ?? null)
            || ! hash_equals($objectsRoot, (string) $component['objects_root_sha256'])) {
            $errors[] = 'Reconstruction objects root mismatch.';
        }

        $expectedOrder = $this->restoreOrder();
        $plan = $component['restore_plan'] ?? null;
        if (! is_array($plan)
            || ($plan['contract'] ?? null) !== 'clinic-reconstruction-restore-plan.v1'
            || ($plan['mode'] ?? null) !== 'staging_only'
            || ($plan['clinical_writes_performed'] ?? null) !== false
            || ($plan['dependency_order'] ?? null) !== $expectedOrder) {
            $errors[] = 'Invalid or non-deterministic reconstruction restore plan.';
        }

        $restricted = $component['restricted_dataset'] ?? null;
        if (! is_array($restricted)
            || ($restricted['available'] ?? null) !== false
            || ($restricted['encryption_required'] ?? null) !== 'kms-envelope'
            || ($restricted['required_permission'] ?? null) !== 'rtms.unblinded.export'
            || ! $this->isSha256($restricted['binding_sha256'] ?? null)) {
            $errors[] = 'Invalid restricted reconstruction binding.';
        }

        return array_values(array_unique($errors));
    }

    /** @return array<string, mixed> */
    private function build(Study $study, ?Subject $subject, bool $includeRestricted): array
    {
        if ($includeRestricted) {
            $this->assertRestrictedExportAvailable();
        }

        $study->loadMissing('tenant');
        $this->externalUuidMaps = [];
        [$rows, $lineage] = $this->selectRows($study, $subject);
        $identityMaps = $this->identityMaps($rows);
        $objects = [];
        $datasets = [];
        $restrictedBindings = [];

        foreach ($this->registry() as $resource => $descriptor) {
            $records = [];
            foreach (($rows[$descriptor['table']] ?? collect()) as $model) {
                $records[] = $this->record(
                    $resource,
                    $descriptor,
                    $model,
                    $identityMaps,
                    $objects,
                    $restrictedBindings,
                );
            }
            usort($records, static fn (array $left, array $right): int => strcmp(
                $left['uuid'].':'.$left['record_sha256'],
                $right['uuid'].':'.$right['record_sha256'],
            ));
            $recordHashes = array_column($records, 'record_sha256');
            $dataset = [
                'resource' => $resource,
                'profile' => $descriptor['profile'],
                'schema_version' => 1,
                'required' => true,
                'depends_on' => $this->dependencies($descriptor['table']),
                'record_count' => count($records),
                'records' => $records,
                'records_sha256' => hash('sha256', CanonicalJson::encode($recordHashes)),
            ];
            $dataset['collection_sha256'] = hash('sha256', CanonicalJson::encode($dataset));
            $datasets[$resource] = $dataset;
        }

        ksort($objects, SORT_STRING);
        sort($restrictedBindings, SORT_STRING);
        $collectionRoots = array_map(
            static fn (array $dataset): string => $dataset['collection_sha256'],
            $datasets,
        );
        $scope = [
            'type' => $subject === null ? 'study' : 'subject',
            'tenant_uuid' => $study->tenant->uuid,
            'study_uuid' => $study->uuid,
            'subject_uuid' => $subject?->uuid,
        ];
        $restorePlan = [
            'contract' => 'clinic-reconstruction-restore-plan.v1',
            'mode' => 'staging_only',
            'dependency_order' => $this->restoreOrder(),
            'clinical_writes_performed' => false,
        ];
        $restrictedBinding = hash('sha256', CanonicalJson::encode([
            'scope' => $scope,
            'records' => $restrictedBindings,
        ]));

        return [
            'contract' => self::CONTRACT,
            'scope' => $scope,
            'datasets' => $datasets,
            'datasets_root_sha256' => hash('sha256', CanonicalJson::encode($collectionRoots)),
            'objects' => $objects,
            'objects_root_sha256' => hash('sha256', CanonicalJson::encode(array_keys($objects))),
            'restore_plan' => $restorePlan,
            'restore_plan_sha256' => hash('sha256', CanonicalJson::encode($restorePlan)),
            'restricted_dataset' => [
                'contract' => 'clinic-reconstruction-restricted-binding.v1',
                'available' => false,
                'requested' => false,
                'required_permission' => 'rtms.unblinded.export',
                'encryption_required' => 'kms-envelope',
                'binding_sha256' => $restrictedBinding,
                'reason' => 'dedicated_kms_envelope_exporter_not_configured',
            ],
            'selection' => [
                'subject_graph_enforced' => $subject !== null,
                'lineage_resource_count' => count(array_filter($lineage)),
                'lineage_resources' => array_keys(array_filter($lineage)),
            ],
        ];
    }

    /**
     * @return array{0: array<string, Collection<int, Model>>, 1: array<string, bool>}
     */
    private function selectRows(Study $study, ?Subject $subject): array
    {
        $registry = $this->registry();
        $rows = [];
        $lineage = [];
        foreach ($registry as $descriptor) {
            $rows[$descriptor['table']] = collect();
            $lineage[$descriptor['table']] = false;
        }

        foreach ($registry as $descriptor) {
            $table = $descriptor['table'];
            $model = $descriptor['model'];
            $query = $model::query();
            if ($table === 'studies') {
                $this->mergeRows($rows[$table], $query->whereKey($study->id)->get());

                continue;
            }
            if ($table === 'subjects') {
                $selected = $query->where('study_id', $study->id)
                    ->when($subject !== null, fn ($builder) => $builder->whereKey($subject->id))
                    ->get();
                $this->mergeRows($rows[$table], $selected);
                $lineage[$table] = true;

                continue;
            }

            if ($subject === null && in_array('study_id', $this->columns($table), true)) {
                $selected = $query->where('study_id', $study->id)->get();
                $this->mergeRows($rows[$table], $selected);
                $lineage[$table] = $selected->isNotEmpty();
            }
        }

        if ($subject !== null) {
            foreach ($registry as $descriptor) {
                $table = $descriptor['table'];
                foreach ($this->foreignKeys($table) as $foreignKey) {
                    foreach ($this->foreignKeyPairs($foreignKey) as [$column, $targetTable, $targetColumn]) {
                        if ($targetTable !== 'subjects' || $targetColumn !== 'id') {
                            continue;
                        }
                        $selected = $descriptor['model']::query()->where($column, $subject->id)->get();
                        if ($selected->isNotEmpty()) {
                            $this->mergeRows($rows[$table], $selected);
                            $lineage[$table] = true;
                        }
                    }
                }
            }
        }

        $changed = true;
        $passes = 0;
        while ($changed && $passes < count($registry) * 2) {
            $changed = false;
            $passes++;

            // Upward closure: every selected row pulls in the exact referenced
            // definitions/evidence parents, never their siblings.
            foreach ($registry as $descriptor) {
                $table = $descriptor['table'];
                if ($rows[$table]->isEmpty()) {
                    continue;
                }
                foreach ($this->foreignKeys($table) as $foreignKey) {
                    foreach ($this->foreignKeyPairs($foreignKey) as [$column, $targetTable, $targetColumn]) {
                        if (! isset($rows[$targetTable]) || $targetColumn !== 'id') {
                            continue;
                        }
                        $ids = $rows[$table]->pluck($column)->filter()->unique()->values();
                        if ($ids->isEmpty()) {
                            continue;
                        }
                        $target = $this->descriptorForTable($targetTable);
                        $before = $rows[$targetTable]->count();
                        $this->mergeRows(
                            $rows[$targetTable],
                            $target['model']::query()->whereIn('id', $ids)->get(),
                        );
                        $changed = $changed || $rows[$targetTable]->count() !== $before;
                    }
                }
            }

            // Downward closure follows participant/study evidence lineage only.
            foreach ($registry as $descriptor) {
                $table = $descriptor['table'];
                foreach ($this->foreignKeys($table) as $foreignKey) {
                    foreach ($this->foreignKeyPairs($foreignKey) as [$column, $targetTable, $targetColumn]) {
                        if (! ($lineage[$targetTable] ?? false) || $targetColumn !== 'id') {
                            continue;
                        }
                        $targetIds = $rows[$targetTable]->pluck('id')->filter()->unique()->values();
                        if ($targetIds->isEmpty()) {
                            continue;
                        }
                        $before = $rows[$table]->count();
                        $selected = $descriptor['model']::query()->whereIn($column, $targetIds)->get();
                        $this->mergeRows($rows[$table], $selected);
                        // The upward pass may have added these rows already, yet their own evidence still has to follow.
                        if ($rows[$table]->count() !== $before || ($selected->isNotEmpty() && ! ($lineage[$table] ?? false))) {
                            $lineage[$table] = true;
                            $changed = true;
                        }
                    }
                }
            }

            if ($subject !== null) {
                $changed = $this->selectPolymorphicSubjectRows($study, $rows, $lineage) || $changed;
            }
        }

        return [$rows, $lineage];
    }

    /**
     * @param  array<string, Collection<int, Model>>  $rows
     * @param  array<string, bool>  $lineage
     */
    private function selectPolymorphicSubjectRows(Study $study, array &$rows, array &$lineage): bool
    {
        $changed = false;
        foreach (['medical_coding_assignments', 'ai_review_cases'] as $table) {
            $descriptor = $this->descriptorForTable($table);
            $candidates = $descriptor['model']::query()->where('study_id', $study->id)->get();
            foreach ($candidates as $candidate) {
                $sourceId = $candidate->getAttribute('source_id');
                $sourceType = strtolower((string) $candidate->getAttribute('source_type'));
                foreach ($this->registry() as $target) {
                    if (! ($lineage[$target['table']] ?? false)
                        || ! $rows[$target['table']]->contains('id', $sourceId)) {
                        continue;
                    }
                    $aliases = [
                        strtolower($target['table']),
                        strtolower(class_basename($target['model'])),
                        strtolower($target['model']),
                    ];
                    if (! in_array($sourceType, $aliases, true)) {
                        continue;
                    }
                    $before = $rows[$table]->count();
                    $this->mergeRows($rows[$table], collect([$candidate]));
                    if ($rows[$table]->count() !== $before || ! ($lineage[$table] ?? false)) {
                        $lineage[$table] = true;
                        $changed = true;
                    }
                }
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, array<int, string>>  $identityMaps
     * @param  array<string, array<string, mixed>>  $objects
     * @param  list<string>  $restrictedBindings
     * @return array<string, mixed>
     */
    private function record(
        string $resource,
        array $descriptor,
        Model $model,
        array $identityMaps,
        array &$objects,
        array &$restrictedBindings,
    ): array {
        $table = $descriptor['table'];
        $refs = [];
        $referenceColumns = [];
        foreach ($this->foreignKeys($table) as $foreignKey) {
            foreach ($this->foreignKeyPairs($foreignKey) as [$column, $targetTable, $targetColumn]) {
                if ($targetColumn !== 'id') {
                    continue;
                }
                $referenceColumns[$column] = true;
                $localId = $model->getRawOriginal($column);
                $refs[$this->referenceName($column)] = $localId === null
                    ? null
                    : $this->uuidFor($targetTable, (int) $localId, $identityMaps);
            }
        }
        ksort($refs, SORT_STRING);

        $state = [];
        $payload = [];
        $objectRefs = [];
        foreach ($this->columns($table) as $column) {
            if (in_array($column, ['id', 'uuid'], true)
                || isset($referenceColumns[$column])
                || str_ends_with($column, '_id')
                || in_array($column, $this->excludedColumns($table), true)) {
                continue;
            }
            $value = $this->sanitize($this->normalize($this->attribute($model, $column)));
            if ($value === null) {
                continue;
            }
            if ($this->isObjectField($column, $value)) {
                $objectRefs[] = $this->objectReference($column, $value, $objects);

                continue;
            }
            if ($this->isStateField($column)) {
                $state[$column] = $value;
            } else {
                $payload[$column] = $value;
            }
        }
        ksort($state, SORT_STRING);
        ksort($payload, SORT_STRING);
        usort($objectRefs, static fn (array $a, array $b): int => strcmp($a['field'], $b['field']));

        $uuid = $model->getAttribute('uuid');
        if (! $this->isUuid($uuid)) {
            $uuid = $this->syntheticUuid($resource, $refs, $state, $payload, $objectRefs);
        }
        $base = [
            'resource' => $resource,
            'uuid' => $uuid,
            'refs' => $refs,
            'state' => $state,
            'payload' => $payload,
            'object_refs' => $objectRefs,
        ];
        if ($this->isRestrictedTable($table)) {
            $restrictedBindings[] = hash('sha256', CanonicalJson::encode([
                'resource' => $resource,
                'uuid' => $uuid,
                'hashes' => array_filter(
                    $payload,
                    static fn (string $key): bool => str_ends_with($key, '_sha256'),
                    ARRAY_FILTER_USE_KEY,
                ),
            ]));
        }
        $base['record_sha256'] = hash('sha256', CanonicalJson::encode($base));

        return $base;
    }

    /** @param array<string, Collection<int, Model>> $rows
     * @return array<string, array<int, string>>
     */
    private function identityMaps(array $rows): array
    {
        $maps = [];
        foreach ($rows as $table => $models) {
            foreach ($models as $model) {
                $uuid = $model->getAttribute('uuid');
                if ($this->isUuid($uuid)) {
                    $maps[$table][(int) $model->getKey()] = $uuid;
                }
            }
        }

        return $maps;
    }

    /** @param array<string, array<int, string>> $identityMaps */
    private function uuidFor(string $table, int $id, array $identityMaps): ?string
    {
        if (isset($identityMaps[$table][$id])) {
            return $identityMaps[$table][$id];
        }
        if (isset($this->externalUuidMaps[$table][$id])) {
            return $this->externalUuidMaps[$table][$id];
        }
        if (! Schema::hasTable($table) || ! in_array('uuid', $this->columns($table), true)) {
            return null;
        }
        $uuid = DB::table($table)->where('id', $id)->value('uuid');
        if (! $this->isUuid($uuid)) {
            return null;
        }
        $this->externalUuidMaps[$table][$id] = $uuid;

        return $uuid;
    }

    /**
     * @param  Collection<int, Model>  $target
     * @param  Collection<int, Model>  $additional
     */
    private function mergeRows(Collection $target, Collection $additional): void
    {
        foreach ($additional as $model) {
            if (! $target->contains(fn (Model $current): bool => $current->getKey() === $model->getKey())) {
                $target->push($model);
            }
        }
    }

    /** @return list<string> */
    private function dependencies(string $table): array
    {
        $resourcesByTable = [];
        foreach ($this->registry() as $resource => $descriptor) {
            $resourcesByTable[$descriptor['table']] = $resource;
        }
        $dependencies = [];
        foreach ($this->foreignKeys($table) as $foreignKey) {
            $target = $foreignKey['foreign_table'] ?? null;
            if (is_string($target) && isset($resourcesByTable[$target]) && $target !== $table) {
                $dependencies[] = $resourcesByTable[$target];
            }
        }
        $dependencies = array_values(array_unique($dependencies));
        $order = array_flip(array_keys($this->registry()));
        usort($dependencies, static fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return $dependencies;
    }

    /** @return list<string> */
    private function restoreOrder(): array
    {
        $remaining = [];
        foreach (array_keys($this->registry()) as $resource) {
            $remaining[$resource] = true;
        }
        $resolved = [];
        while ($remaining !== []) {
            $progress = false;
            foreach (array_keys($remaining) as $resource) {
                $table = $this->registry()[$resource]['table'];
                $dependencies = array_filter(
                    $this->dependencies($table),
                    static fn (string $dependency): bool => $dependency !== $resource,
                );
                if (array_diff($dependencies, $resolved) !== []) {
                    continue;
                }
                $resolved[] = $resource;
                unset($remaining[$resource]);
                $progress = true;
            }
            if (! $progress) {
                // Composite/cyclic database constraints are restored as one
                // deterministic deferred-constraint group.
                array_push($resolved, ...array_keys($remaining));
                break;
            }
        }

        return $resolved;
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }

    /** @return list<array<string, mixed>> */
    private function foreignKeys(string $table): array
    {
        return $this->foreignKeys[$table] ??= Schema::getForeignKeys($table);
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function foreignKeyPairs(array $foreignKey): array
    {
        $pairs = [];
        foreach (($foreignKey['columns'] ?? []) as $index => $column) {
            $target = $foreignKey['foreign_table'] ?? null;
            $targetColumn = $foreignKey['foreign_columns'][$index] ?? null;
            if (is_string($column) && is_string($target) && is_string($targetColumn)) {
                $pairs[] = [$column, $target, $targetColumn];
            }
        }

        return $pairs;
    }

    private function referenceName(string $column): string
    {
        return str_ends_with($column, '_id')
            ? substr($column, 0, -3).'_uuid'
            : $column.'_uuid';
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if ($value instanceof JsonSerializable) {
            return $this->normalize($value->jsonSerialize());
        }
        if ($value instanceof Collection) {
            return $this->normalize($value->all());
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->normalize($item);
            }
        }

        return $value;
    }

    private function attribute(Model $model, string $column): mixed
    {
        try {
            return $model->getAttribute($column);
        } catch (DecryptException) {
            // Historical fixtures and pre-encryption records can contain the
            // original clear value. A valid Laravel ciphertext is always
            // decrypted above. Ciphertext from another APP_KEY fails closed
            // and is never serialized from getRawOriginal().
            $raw = $model->getRawOriginal($column);
            if (! is_string($raw)) {
                return $raw;
            }
            if ($this->looksLikeLaravelCiphertext($raw)) {
                throw new DomainException("Unable to decrypt {$model->getTable()}.{$column} for reconstruction.");
            }
            try {
                return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $raw;
            }
        }
    }

    private function looksLikeLaravelCiphertext(string $value): bool
    {
        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            return false;
        }
        $payload = json_decode($decoded, true);

        return is_array($payload)
            && isset($payload['iv'], $payload['value'], $payload['mac'])
            && is_string($payload['iv'])
            && is_string($payload['value'])
            && is_string($payload['mac']);
    }

    private function sanitize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $sanitized = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isForbiddenKey($key)) {
                continue;
            }
            $sanitized[$key] = $this->sanitize($item);
        }

        return $sanitized;
    }

    /** @param array<string, array<string, mixed>> $objects
     * @return array<string, mixed>
     */
    private function objectReference(string $field, mixed $value, array &$objects): array
    {
        $mediaType = is_string($value) ? 'text/plain; charset=utf-8' : 'application/json';
        $bytes = is_string($value) ? $value : CanonicalJson::encode($value);
        $sha = hash('sha256', $bytes);
        $objects[$sha] = [
            'sha256' => $sha,
            'media_type' => $mediaType,
            'encoding' => 'base64',
            'byte_length' => strlen($bytes),
            'content_base64' => base64_encode($bytes),
        ];

        return [
            'field' => $field,
            'sha256' => $sha,
            'media_type' => $mediaType,
            'byte_length' => strlen($bytes),
        ];
    }

    /** @return list<string> */
    private function verifyObjects(mixed $objects): array
    {
        if (! is_array($objects)) {
            return ['Reconstruction object collection is missing.'];
        }
        $errors = [];
        $keys = array_keys($objects);
        $sorted = $keys;
        sort($sorted, SORT_STRING);
        if ($keys !== $sorted) {
            $errors[] = 'Reconstruction objects are not in deterministic order.';
        }
        foreach ($objects as $sha => $object) {
            if (! $this->isSha256($sha) || ! is_array($object)) {
                $errors[] = 'Invalid reconstruction object declaration.';

                continue;
            }
            $bytes = base64_decode((string) ($object['content_base64'] ?? ''), true);
            if ($bytes === false
                || ($object['encoding'] ?? null) !== 'base64'
                || ($object['byte_length'] ?? null) !== strlen($bytes)
                || ($object['sha256'] ?? null) !== $sha
                || ! hash_equals($sha, hash('sha256', $bytes))) {
                $errors[] = "Reconstruction object hash mismatch for {$sha}.";
            }
        }

        return $errors;
    }

    private function isObjectField(string $column, mixed $value): bool
    {
        return in_array($column, [
            'data', 'schema', 'definition', 'manifest', 'strategy', 'metric_definitions',
            'initial_snapshot', 'canonical_payload', 'snapshot_payload', 'package_payload',
            'receipt_payload', 'source_snapshot', 'source_line_snapshot', 'input_manifest',
            'policy_snapshot', 'transform_definition', 'decision_evidence', 'evidence_payload',
            'dispatch_evidence', 'receipt_evidence', 'temperature_evidence',
            'quarantine_decision_evidence', 'counts_snapshot', 'listing_snapshot',
            'input_snapshot', 'output_snapshot', 'base_snapshot', 'proposed_snapshot',
            'diff', 'impact_analysis', 'payload_xml', 'validation_report',
        ], true) || (is_string($value) && strlen($value) > 2048);
    }

    private function isStateField(string $column): bool
    {
        return preg_match('/(^status$|_status$|^version$|_version$|^sequence$|_count$|^is_|^has_|^requires_|^serious$|^active$|_at$|^date_|_date$|^validity$|^decision$|^disposition$|^classification$|^type$)/', $column) === 1;
    }

    /** @return list<string> */
    private function excludedColumns(string $table): array
    {
        $global = [
            'remember_token', 'password', 'token', 'claim_token', 'claim_token_sha256',
            'ip_address', 'user_agent',
        ];
        $specific = [
            'subjects' => ['identity_vault_reference', 'attributes'],
            'study_sites' => ['contact'],
            'clinical_integrations' => ['shared_secret', 'key_id'],
            'inbound_clinical_messages' => ['nonce', 'payload', 'normalized_payload', 'processing_error', 'validation_errors'],
            'participant_evidence_envelopes' => ['nonce', 'payload', 'validation_errors', 'review_reason'],
            'safety_events' => ['narrative'],
            'crf_signatures' => ['signer_name_snapshot'],
            'regulated_safety_followups' => ['narrative'],
            'regulated_e2b_outbox' => ['last_error', 'claimed_by_adapter', 'idempotency_key'],
            'regulated_emergency_unblind_disclosures' => ['disclosed_to', 'reason'],
            'regulated_emergency_unblind_reviews' => ['notes'],
            'regulated_rtms_schedule_slots' => ['stratum_code', 'allocation_code', 'treatment_arm'],
            'regulated_rtms_randomizations' => ['stratification', 'treatment_arm'],
            'regulated_rtms_kits' => ['treatment_arm'],
            'regulated_imp_products' => ['treatment_arm'],
            'regulated_blind_break_requests' => ['reason'],
            'regulated_access_grants' => ['training_evidence_reference'],
            'regulated_access_grant_events' => ['evidence_reference'],
        ];

        return array_values(array_unique(array_merge($global, $specific[$table] ?? [])));
    }

    private function containsForbiddenKey(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isForbiddenKey($key)) {
                return true;
            }
            if ($this->containsForbiddenKey($item)) {
                return true;
            }
        }

        return false;
    }

    private function isForbiddenKey(string $key): bool
    {
        return in_array(strtolower($key), [
            'identity_vault_reference', 'attributes', 'treatment_arm', 'stratification',
            'shared_secret', 'secret', 'password', 'token', 'api_key', 'private_key',
            'email', 'phone', 'telephone', 'address', 'first_name', 'last_name',
            'full_name', 'date_of_birth', 'birth_date', 'dob', 'pesel', 'mrn',
            'patient_name', 'subject_name', 'user_agent', 'ip_address',
        ], true);
    }

    private function isRestrictedTable(string $table): bool
    {
        return in_array($table, [
            'regulated_rtms_schedule_slots', 'regulated_rtms_randomizations',
            'regulated_rtms_kits', 'regulated_imp_products',
            'regulated_blind_break_requests', 'regulated_emergency_unblind_disclosures',
            'regulated_emergency_unblind_reviews',
        ], true);
    }

    private function isUuid(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }

    private function isSha256(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }

    /** @param array<string, mixed> $refs
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $objectRefs
     */
    private function syntheticUuid(string $resource, array $refs, array $state, array $payload, array $objectRefs): string
    {
        $hex = hash('sha256', CanonicalJson::encode(compact('resource', 'refs', 'state', 'payload', 'objectRefs')));

        return sprintf(
            '%s-%s-5%s-%s%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            dechex((hexdec($hex[16]) & 0x3) | 0x8),
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }

    /** @return array{model: class-string<Model>, table: string, profile: string} */
    private function descriptorForTable(string $table): array
    {
        foreach ($this->registry() as $descriptor) {
            if ($descriptor['table'] === $table) {
                return $descriptor;
            }
        }

        throw new DomainException("Unregistered reconstruction table {$table}.");
    }

    /**
     * @return array<string, array{model: class-string<Model>, table: string, profile: string}>
     */
    private function registry(): array
    {
        if ($this->registryCache !== null) {
            return $this->registryCache;
        }

        $groups = [
            'common' => [
                Study::class, StudySite::class,
                StudyMembership::class, Subject::class,
                ConsentDocument::class, SubjectConsent::class,
                VisitTemplate::class, SubjectVisit::class,
                CrfForm::class, CrfFormExpectation::class,
                CrfFormExpectationEvent::class, CrfFormInstance::class,
                CrfRepeatingGroupRow::class, CrfRuleExecution::class,
                CrfSignature::class, CrfSignatureInvalidation::class,
                CrfUnlockRequest::class, DataQuery::class,
                QueryEvent::class, DataReviewMark::class,
                EligibilityAssessment::class, SafetyEvent::class,
                ParticipantEvidenceEnvelope::class,
                SubjectProcessingRestriction::class,
                ProtocolAmendment::class,
                ReconsentTask::class, ProtocolDeviation::class,
                SoftFreeze::class, StudyBuildRelease::class,
                StudyBuildActivation::class, StudyBuildConsentRequirement::class,
                ClinicalIntegration::class, ClinicalMappingVersion::class,
                InboundClinicalMessage::class, ClinicalReconciliationItem::class,
                MedicalCodingAssignment::class, MonitoringPlanRelease::class,
                MonitoringRiskSnapshot::class, MonitoringFinding::class,
                MonitoringFindingEvent::class, MonitoringCapaAction::class,
                AiUseCaseRelease::class, AiReviewCase::class,
                AiReviewEvent::class, RecordRetentionPolicy::class,
                LegalHold::class, ArchiveCheckpoint::class,
                StudyArchiveRequest::class,
            ],
            'mixed' => [
                RegulatedStudyProfile::class, RegulatedAccessGrant::class,
                RegulatedAccessGrantEvent::class,
            ],
            'B' => [
                RegulatedSafetyCase::class, RegulatedSafetyFollowup::class,
                RegulatedSafetyCaseVersion::class, RegulatedSafetyAssessment::class,
                RegulatedSafetyMedicalReview::class, SusarSnapshot::class,
                E2bTransmission::class, E2bOutbox::class,
                E2bReceipt::class, PvReconciliation::class,
                PvReconciliationRun::class, PvReconciliationItem::class,
                RegulatedReportingPackage::class, RtmsDesign::class,
                RtmsSchedule::class, RtmsScheduleSlot::class,
                RtmsKit::class, RtmsRandomization::class,
                BlindBreakRequest::class, EmergencyUnblindDisclosure::class,
                EmergencyUnblindReview::class, ImpProduct::class,
                ImpBatch::class, ImpShipment::class,
                ImpSupplyEvent::class, ImpAccountabilityEntry::class,
                ImpReconciliation::class, RegulatoryNotification::class,
                RegulatoryClockEvent::class, RegulatorySubmissionReceipt::class,
            ],
            'C' => [
                RegulatedPlanVersion::class, RegulatedPlanEndpoint::class,
                RegulatedPlanJurisdiction::class, RegulatedArtifact::class,
                RegulatedSubmission::class, RegulatedSubmissionArtifact::class,
                RegulatedSubmissionReceipt::class, RegulatedDevice::class,
                RegulatedDeviceUnit::class, RegulatedDeviceUnitEvent::class,
                DeviceIncident::class, DeviceAccountabilityEntry::class,
                RegulatedMdrSafetyVersion::class, RegulatedMdrReportabilitySnapshot::class,
                RegulatedMdrCapa::class, RegulatedMdrCapaAction::class,
                RegulatedMdrCapaEffectivenessReview::class,
            ],
            'D' => [
                RegulatedExecutionRelease::class, RegulatedAnalyzer::class,
                RegulatedAssay::class, RegulatedSpecimen::class,
                SpecimenCustodyEvent::class, RegulatedSpecimenVolumeEvent::class,
                RegulatedLabRun::class, RegulatedLabQcResult::class,
                RegulatedLabQcDecision::class, RegulatedIvdrResultSource::class,
                PerformanceResult::class, RegulatedIvdrAnalysisSnapshot::class,
                RegulatedIvdrAnalysisPopulation::class,
            ],
        ];

        $registry = [];
        foreach ($groups as $profile => $models) {
            foreach ($models as $modelClass) {
                $model = new $modelClass;
                $table = $model->getTable();
                $registry[strtolower($profile).'.'.$table] = [
                    'model' => $modelClass,
                    'table' => $table,
                    'profile' => $profile,
                ];
            }
        }

        return $this->registryCache = $registry;
    }
}
