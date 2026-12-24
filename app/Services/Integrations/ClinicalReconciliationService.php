<?php

namespace App\Services\Integrations;

use App\Models\ClinicalMappingVersion;
use App\Models\ClinicalReconciliationItem;
use App\Models\CrfFormInstance;
use App\Models\InboundClinicalMessage;
use App\Models\LegalHold;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use App\Services\Crf\CrfDataService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClinicalReconciliationService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly CrfDataService $crfData,
    ) {}

    public function stage(
        InboundClinicalMessage $message,
        ClinicalMappingVersion $mapping,
        CrfFormInstance $instance,
        User $actor,
        Request $request,
    ): ClinicalReconciliationItem {
        $instance->loadMissing('visit.subject.study.tenant');
        if ($mapping->status !== 'approved' || $mapping->approved_at === null) {
            throw ValidationException::withMessages(['mapping' => 'Only an independently approved mapping may be used.']);
        }
        if ($message->status !== 'received'
            || $message->validation_status !== 'locally_validated'
            || $message->payload === null) {
            throw ValidationException::withMessages(['message' => 'Only a non-quarantined message with retained evidence may be reconciled.']);
        }
        if ($mapping->clinical_integration_id !== $message->clinical_integration_id
            || $mapping->study_id !== $instance->study_id
            || $mapping->crf_form_id !== $instance->crf_form_id
            || $message->integration->study_id !== $instance->study_id) {
            abort(404);
        }

        $subject = $instance->visit->subject;
        $integration = $message->integration;
        if ($integration->study_site_id !== null && $integration->study_site_id !== $subject->study_site_id) {
            abort(404);
        }
        $subjectTokens = data_get($message->normalized_payload, 'subject_tokens');
        $subjectToken = data_get($message->normalized_payload, 'subject_token');
        if (! is_array($subjectTokens)
            || count($subjectTokens) !== 1
            || ! is_string($subjectTokens[0] ?? null)
            || ! is_string($subjectToken)
            || ! hash_equals($subjectTokens[0], $subjectToken)) {
            throw ValidationException::withMessages([
                'subject' => 'Subject-bound source evidence must contain exactly one internally consistent participant token.',
            ]);
        }
        if (! hash_equals($subject->uuid, $subjectToken)
            && ! hash_equals($subject->subject_key, $subjectToken)) {
            throw ValidationException::withMessages([
                'subject' => 'Token uczestnika ze źródła nie odpowiada ręcznie wybranej instancji eCRF.',
            ]);
        }

        $root = str_starts_with($mapping->source_expression, 'payload.')
            ? $message->payload
            : ($message->normalized_payload ?? []);
        $path = Str::after($mapping->source_expression, '.');
        $sourceValue = data_get($root, $path, new \stdClass);
        if ($sourceValue instanceof \stdClass) {
            throw ValidationException::withMessages(['source_expression' => 'The approved source expression did not resolve in this message.']);
        }
        [$normalizedValue, $discrepancies] = $this->normalize($sourceValue, $mapping->transform_definition ?? []);

        return DB::transaction(function () use ($message, $mapping, $instance, $actor, $request, $sourceValue, $normalizedValue, $discrepancies): ClinicalReconciliationItem {
            $item = ClinicalReconciliationItem::query()->create([
                'uuid' => (string) Str::uuid(),
                'clinical_integration_id' => $message->clinical_integration_id,
                'inbound_clinical_message_id' => $message->id,
                'clinical_mapping_version_id' => $mapping->id,
                'study_id' => $instance->study_id,
                'subject_id' => $instance->visit->subject_id,
                'crf_form_instance_id' => $instance->id,
                'crf_form_id' => $instance->crf_form_id,
                'source_record_key' => $message->external_message_id,
                'target_field_path' => $mapping->target_field_path,
                'source_value' => ['value' => $sourceValue],
                'normalized_value' => ['value' => $normalizedValue],
                'source_value_sha256' => hash('sha256', CanonicalJson::encode(['value' => $sourceValue])),
                'status' => $discrepancies === [] ? 'pending' : 'exception',
                'discrepancies' => $discrepancies,
                'expected_crf_revision' => $instance->revision,
            ]);
            if (LegalHold::query()->where('subject_id', $instance->visit->subject_id)->where('status', 'active')->exists()) {
                $message->update(['legal_hold' => true]);
            }
            $study = $instance->visit->subject->study;
            $this->audit->record($study->tenant, $study, $actor, 'integration.reconciliation_staged', $item, [
                'reconciliation_uuid' => $item->uuid,
                'message_uuid' => $message->uuid,
                'payload_sha256' => $message->payload_sha256,
                'mapping_uuid' => $mapping->uuid,
                'mapping_sha256' => $mapping->definition_sha256,
                'target_instance_uuid' => $instance->uuid,
                'target_field_path' => $mapping->target_field_path,
                'expected_crf_revision' => $instance->revision,
                'discrepancy_count' => count($discrepancies),
                'auto_written_to_crf' => false,
            ], 'Source value staged for human reconciliation', $request);

            return $item;
        }, 3);
    }

    public function apply(
        ClinicalReconciliationItem $item,
        User $actor,
        string $reason,
        Request $request,
    ): ClinicalReconciliationItem {
        return DB::transaction(function () use ($item, $actor, $reason, $request): ClinicalReconciliationItem {
            $locked = ClinicalReconciliationItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing(['formInstance.visit.subject.study.tenant', 'mapping', 'message']);
            if ($locked->status !== 'pending' || ($locked->discrepancies ?? []) !== []) {
                throw ValidationException::withMessages(['status' => 'Only a discrepancy-free pending reconciliation item may be applied.']);
            }

            $instance = $locked->formInstance;
            if ($instance === null || $locked->expected_crf_revision !== $instance->revision) {
                throw ValidationException::withMessages(['revision' => 'CRF changed after staging. Create a new reconciliation item.']);
            }
            $data = $instance->data ?? [];
            data_set($data, $locked->target_field_path, data_get($locked->normalized_value, 'value'));
            $updated = $this->crfData->save(
                $instance,
                $data,
                $instance->revision,
                $reason,
                $actor,
                $request,
            );

            $locked->update([
                'status' => 'applied',
                'review_reason' => $reason,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'applied_by' => $actor->id,
                'applied_at' => now(),
            ]);
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'integration.reconciliation_applied', $locked, [
                'reconciliation_uuid' => $locked->uuid,
                'message_uuid' => $locked->message->uuid,
                'payload_sha256' => $locked->message->payload_sha256,
                'mapping_uuid' => $locked->mapping->uuid,
                'mapping_sha256' => $locked->mapping->definition_sha256,
                'target_instance_uuid' => $updated->uuid,
                'target_revision_after' => $updated->revision,
                'target_data_sha256' => $updated->data_sha256,
                'human_reviewed' => true,
            ], $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    public function reject(ClinicalReconciliationItem $item, User $actor, string $reason, Request $request): ClinicalReconciliationItem
    {
        if (! in_array($item->status, ['pending', 'exception'], true)) {
            throw ValidationException::withMessages(['status' => 'Reconciliation item was already decided.']);
        }

        return DB::transaction(function () use ($item, $actor, $reason, $request): ClinicalReconciliationItem {
            $locked = ClinicalReconciliationItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['pending', 'exception'], true)) {
                throw ValidationException::withMessages(['status' => 'Reconciliation item was already decided.']);
            }
            $locked->update(['status' => 'rejected', 'review_reason' => $reason, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
            $locked->loadMissing('study.tenant');
            $this->audit->record($locked->study->tenant, $locked->study, $actor, 'integration.reconciliation_rejected', $locked, [
                'reconciliation_uuid' => $locked->uuid,
                'source_value_sha256' => $locked->source_value_sha256,
            ], $reason, $request);

            return $locked->fresh();
        }, 3);
    }

    private function normalize(mixed $value, array $transform): array
    {
        $discrepancies = [];
        $type = (string) ($transform['type'] ?? 'string');
        $normalized = $value;
        if ($type === 'number') {
            if (! is_numeric($value)) {
                return [$value, [['code' => 'not-numeric', 'message' => 'Source value is not numeric.']]];
            }
            $normalized = ((float) $value * (float) ($transform['scale'] ?? 1)) + (float) ($transform['offset'] ?? 0);
        } elseif ($type === 'integer') {
            if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                return [$value, [['code' => 'not-integer', 'message' => 'Source value is not an integer.']]];
            }
            $normalized = (int) $value;
        } elseif ($type === 'boolean') {
            $normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($normalized === null) {
                $discrepancies[] = ['code' => 'not-boolean', 'message' => 'Source value cannot be normalized to boolean.'];
            }
        } elseif (is_scalar($value) || $value === null) {
            $normalized = $value === null ? null : (string) $value;
        } else {
            $discrepancies[] = ['code' => 'non-scalar', 'message' => 'Source expression must resolve to a scalar value.'];
        }

        return [$normalized, $discrepancies];
    }
}
