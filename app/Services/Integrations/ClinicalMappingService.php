<?php

namespace App\Services\Integrations;

use App\Models\ClinicalIntegration;
use App\Models\ClinicalMappingVersion;
use App\Models\CrfForm;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Audit\CanonicalJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClinicalMappingService
{
    public function __construct(private readonly AuditTrailService $audit) {}

    public function create(
        ClinicalIntegration $integration,
        CrfForm $form,
        array $definition,
        User $actor,
        Request $request,
    ): ClinicalMappingVersion {
        abort_unless($integration->study_id !== null && $integration->study_id === $form->study_id, 404);
        $knownPaths = collect($form->schema_definition['fields'] ?? [])->pluck('path');
        if (! $knownPaths->contains($definition['target_field_path'])) {
            throw ValidationException::withMessages(['target_field_path' => 'Target field does not exist in the selected CRF version.']);
        }
        if (preg_match('/^(payload|normalized)\.[A-Za-z0-9_.-]{1,900}$/', $definition['source_expression']) !== 1) {
            throw ValidationException::withMessages(['source_expression' => 'Use a bounded payload.* or normalized.* dot path.']);
        }

        return DB::transaction(function () use ($integration, $form, $definition, $actor, $request): ClinicalMappingVersion {
            // Serialize version allocation on the parent row. PostgreSQL does
            // not permit SELECT MAX(...) FOR UPDATE.
            $lockedIntegration = ClinicalIntegration::query()
                ->whereKey($integration->id)
                ->lockForUpdate()
                ->firstOrFail();
            $version = (int) ClinicalMappingVersion::query()
                ->where('clinical_integration_id', $lockedIntegration->id)
                ->max('version') + 1;
            $canonicalDefinition = [
                'source_standard' => $definition['source_standard'],
                'source_profile' => $definition['source_profile'] ?? null,
                'source_expression' => $definition['source_expression'],
                'target_form_uuid' => $form->uuid,
                'target_form_version' => $form->version,
                'target_field_path' => $definition['target_field_path'],
                'transform_definition' => $definition['transform_definition'] ?? [],
            ];
            $mapping = ClinicalMappingVersion::query()->create([
                'uuid' => (string) Str::uuid(),
                'clinical_integration_id' => $lockedIntegration->id,
                'study_id' => $form->study_id,
                'crf_form_id' => $form->id,
                'version' => $version,
                'name' => $definition['name'],
                'source_standard' => $definition['source_standard'],
                'source_profile' => $definition['source_profile'] ?? null,
                'source_expression' => $definition['source_expression'],
                'target_field_path' => $definition['target_field_path'],
                'transform_definition' => $definition['transform_definition'] ?? [],
                'definition_sha256' => hash('sha256', CanonicalJson::encode($canonicalDefinition)),
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            $lockedIntegration->loadMissing(['tenant', 'study']);
            $this->audit->record($lockedIntegration->tenant, $lockedIntegration->study, $actor, 'integration.mapping_created', $mapping, [
                'mapping_uuid' => $mapping->uuid,
                'mapping_version' => $mapping->version,
                'definition_sha256' => $mapping->definition_sha256,
                'target_form_uuid' => $form->uuid,
                'target_field_path' => $mapping->target_field_path,
            ], 'Versioned integration mapping drafted', $request);

            return $mapping;
        }, 3);
    }

    public function approve(
        ClinicalMappingVersion $mapping,
        User $actor,
        string $password,
        Request $request,
    ): ClinicalMappingVersion {
        if (! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Password confirmation failed.']);
        }
        if ($mapping->created_by === $actor->id) {
            throw ValidationException::withMessages(['approval' => 'Mapping approval requires an independent user.']);
        }
        if ($mapping->status !== 'draft' || $mapping->approved_at !== null) {
            throw ValidationException::withMessages(['status' => 'Only a draft mapping can be approved.']);
        }

        return DB::transaction(function () use ($mapping, $actor, $request): ClinicalMappingVersion {
            $locked = ClinicalMappingVersion::query()->whereKey($mapping->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft' || $locked->approved_at !== null) {
                throw ValidationException::withMessages(['status' => 'Mapping was already decided.']);
            }
            $locked->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'effective_from' => now(),
            ]);
            $locked->loadMissing(['integration.tenant', 'study']);
            $this->audit->record($locked->integration->tenant, $locked->study, $actor, 'integration.mapping_approved', $locked, [
                'mapping_uuid' => $locked->uuid,
                'mapping_version' => $locked->version,
                'definition_sha256' => $locked->definition_sha256,
            ], 'Independent mapping approval with password re-authentication', $request);

            return $locked->fresh();
        }, 3);
    }
}
