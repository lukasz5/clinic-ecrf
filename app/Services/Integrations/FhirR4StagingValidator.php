<?php

namespace App\Services\Integrations;

use App\Models\ClinicalIntegration;
use App\Services\Audit\CanonicalJson;

class FhirR4StagingValidator
{
    /** @var list<string> */
    private const QUARANTINED_ELEMENTS = [
        'identifier', 'text', 'contained', 'note', 'name', 'telecom', 'address',
        'birthDate', 'photo', 'contact', 'deceasedBoolean', 'deceasedDateTime',
        'maritalStatus', 'communication', 'valueString',
    ];

    public function validate(array $payload, ClinicalIntegration $integration): array
    {
        $errors = [];
        $warnings = [];
        $this->validateResource($payload, '$', $integration, $errors, $warnings);
        $this->validateIdentityAndReferences($payload, '$', $errors);

        $subjectTokens = $this->subjectTokens($payload);
        $subjectBoundResourceCount = $this->subjectBoundResourceCount($payload);
        if ($subjectBoundResourceCount > 0 && count($subjectTokens) !== 1) {
            $errors[] = [
                'path' => '$',
                'code' => count($subjectTokens) > 1 ? 'mixed-subjects' : 'subject-token-required',
                'message' => 'Subject-bound staging requires exactly one approved pseudonymous participant token.',
            ];
        }

        $profiles = array_values(array_filter(
            (array) data_get($payload, 'meta.profile', []),
            static fn (mixed $profile): bool => is_string($profile) && filter_var($profile, FILTER_VALIDATE_URL) !== false,
        ));
        $normalized = [
            'standard' => 'FHIR R4 4.0.1',
            'resource_type' => $payload['resourceType'] ?? null,
            'resource_id' => is_string($payload['id'] ?? null) ? $payload['id'] : null,
            'profiles' => $profiles,
            'subject_token' => count($subjectTokens) === 1 ? $subjectTokens[0] : null,
            'subject_tokens' => $subjectTokens,
            'subject_bound_resource_count' => $subjectBoundResourceCount,
            'observations' => $this->observations($payload),
            'warnings' => $warnings,
        ];

        return [
            'status' => $errors === [] ? 'locally_validated' : 'invalid',
            'errors' => $errors,
            'warnings' => $warnings,
            'declared_profile' => $profiles[0] ?? null,
            'normalized_payload' => $normalized,
            'canonical_sha256' => hash('sha256', CanonicalJson::encode($payload)),
        ];
    }

    private function validateResource(
        array $resource,
        string $path,
        ClinicalIntegration $integration,
        array &$errors,
        array &$warnings,
    ): void {
        $resourceType = $resource['resourceType'] ?? null;
        if (! is_string($resourceType) || preg_match('/^[A-Z][A-Za-z0-9]+$/', $resourceType) !== 1) {
            $errors[] = ['path' => $path.'.resourceType', 'code' => 'required', 'message' => 'FHIR resourceType is missing or malformed.'];

            return;
        }

        $allowedTypes = $integration->allowed_resource_types ?: config('clinic.hl7_gate.default_resource_types');
        if (! in_array($resourceType, $allowedTypes, true)) {
            $errors[] = ['path' => $path.'.resourceType', 'code' => 'not-allowed', 'message' => 'Resource type is outside the integration allowlist.'];
        }

        $allowedElements = (array) data_get(config('clinic.hl7_gate.fhir_allowed_elements'), $resourceType, []);
        if ($allowedElements === []) {
            $errors[] = [
                'path' => $path.'.resourceType',
                'code' => 'unsupported-staging-subset',
                'message' => 'No controlled local staging subset is implemented for this resource type.',
            ];
        } else {
            $this->validateKeys($resource, $allowedElements, $path, $errors);
        }

        $this->validateProfiles($resource, $resourceType, $path, $integration, $errors);
        $this->validateMeta($resource['meta'] ?? null, $path.'.meta', $errors);

        if ($resourceType === 'Observation') {
            $this->validateObservation($resource, $path, $integration, $errors, $warnings);
        }

        if ($resourceType === 'Bundle') {
            if (! is_array($resource['entry'] ?? null) || ! array_is_list($resource['entry'])) {
                $errors[] = ['path' => $path.'.entry', 'code' => 'required', 'message' => 'Bundle.entry must be an array.'];

                return;
            }
            foreach ($resource['entry'] as $index => $entry) {
                $entryPath = $path.'.entry.'.$index;
                if (! is_array($entry) || array_is_list($entry)) {
                    $errors[] = ['path' => $entryPath, 'code' => 'invalid', 'message' => 'Bundle entry must be an object.'];

                    continue;
                }
                $this->validateKeys($entry, ['resource'], $entryPath, $errors);
                if (! is_array($entry['resource'] ?? null) || array_is_list($entry['resource'])) {
                    $errors[] = ['path' => $entryPath.'.resource', 'code' => 'required', 'message' => 'Bundle entry has no resource.'];

                    continue;
                }
                $this->validateResource($entry['resource'], $entryPath.'.resource', $integration, $errors, $warnings);
            }
        }
    }

    private function validateObservation(
        array $resource,
        string $path,
        ClinicalIntegration $integration,
        array &$errors,
        array &$warnings,
    ): void {
        $allowedStatuses = ['registered', 'preliminary', 'final', 'amended', 'corrected', 'cancelled', 'entered-in-error', 'unknown'];
        if (! is_string($resource['status'] ?? null) || ! in_array($resource['status'], $allowedStatuses, true)) {
            $errors[] = ['path' => $path.'.status', 'code' => 'required', 'message' => 'Observation.status must be a supported R4 status code.'];
        }

        if (! is_array($resource['code'] ?? null) || array_is_list($resource['code'])) {
            $errors[] = ['path' => $path.'.code', 'code' => 'required', 'message' => 'Observation.code is required.'];
        } else {
            $this->validateCodeableConcept($resource['code'], $path.'.code', $errors, true);
        }

        foreach ((array) ($resource['category'] ?? []) as $index => $concept) {
            $this->validateCodeableConcept($concept, $path.'.category.'.$index, $errors);
        }
        foreach ((array) ($resource['interpretation'] ?? []) as $index => $concept) {
            $this->validateCodeableConcept($concept, $path.'.interpretation.'.$index, $errors);
        }
        foreach (['dataAbsentReason', 'method', 'bodySite'] as $element) {
            if (array_key_exists($element, $resource)) {
                $this->validateCodeableConcept($resource[$element], $path.'.'.$element, $errors);
            }
        }

        $subject = $resource['subject'] ?? null;
        if (! is_array($subject) || array_is_list($subject)) {
            $errors[] = [
                'path' => $path.'.subject.reference',
                'code' => 'subject-token-required',
                'message' => 'Observation requires one approved pseudonymous Patient reference.',
            ];
        } else {
            $this->validateReference($subject, $path.'.subject', $integration, $errors, true);
        }

        foreach ((array) ($resource['performer'] ?? []) as $index => $reference) {
            $this->validateReference($reference, $path.'.performer.'.$index, $integration, $errors, false);
        }
        if (array_key_exists('specimen', $resource)) {
            $this->validateReference($resource['specimen'], $path.'.specimen', $integration, $errors, false);
        }

        if (array_key_exists('valueQuantity', $resource)) {
            $this->validateQuantity($resource['valueQuantity'], $path.'.valueQuantity', $errors, $warnings, true);
        }
        if (array_key_exists('valueInteger', $resource)
            && filter_var($resource['valueInteger'], FILTER_VALIDATE_INT) === false) {
            $errors[] = ['path' => $path.'.valueInteger', 'code' => 'invalid', 'message' => 'Observation.valueInteger must be an integer.'];
        }
        if (array_key_exists('valueDecimal', $resource) && ! is_numeric($resource['valueDecimal'])) {
            $errors[] = ['path' => $path.'.valueDecimal', 'code' => 'invalid', 'message' => 'Observation.valueDecimal must be numeric.'];
        }
        if (array_key_exists('valueBoolean', $resource) && ! is_bool($resource['valueBoolean'])) {
            $errors[] = ['path' => $path.'.valueBoolean', 'code' => 'invalid', 'message' => 'Observation.valueBoolean must be a boolean.'];
        }
        $valueElements = array_values(array_filter(
            ['valueQuantity', 'valueInteger', 'valueDecimal', 'valueBoolean'],
            fn (string $element): bool => array_key_exists($element, $resource),
        ));
        if (count($valueElements) > 1 || ($valueElements !== [] && array_key_exists('dataAbsentReason', $resource))) {
            $errors[] = [
                'path' => $path,
                'code' => 'observation-value-cardinality',
                'message' => 'Observation may contain one controlled value or dataAbsentReason, but not both.',
            ];
        }
        if (array_key_exists('effectivePeriod', $resource)) {
            if (! is_array($resource['effectivePeriod']) || array_is_list($resource['effectivePeriod'])) {
                $errors[] = ['path' => $path.'.effectivePeriod', 'code' => 'invalid', 'message' => 'Period must be an object.'];
            } else {
                $this->validateKeys($resource['effectivePeriod'], ['start', 'end'], $path.'.effectivePeriod', $errors);
            }
        }
        foreach ((array) ($resource['referenceRange'] ?? []) as $index => $range) {
            $rangePath = $path.'.referenceRange.'.$index;
            if (! is_array($range) || array_is_list($range)) {
                $errors[] = ['path' => $rangePath, 'code' => 'invalid', 'message' => 'Reference range must be an object.'];

                continue;
            }
            $this->validateKeys($range, ['low', 'high', 'type', 'appliesTo', 'age'], $rangePath, $errors);
            foreach (['low', 'high'] as $bound) {
                if (isset($range[$bound])) {
                    $this->validateQuantity($range[$bound], $rangePath.'.'.$bound, $errors, $warnings, false);
                }
            }
            if (isset($range['type'])) {
                $this->validateCodeableConcept($range['type'], $rangePath.'.type', $errors);
            }
            foreach ((array) ($range['appliesTo'] ?? []) as $appliesIndex => $concept) {
                $this->validateCodeableConcept($concept, $rangePath.'.appliesTo.'.$appliesIndex, $errors);
            }
            if (isset($range['age'])) {
                if (! is_array($range['age']) || array_is_list($range['age'])) {
                    $errors[] = ['path' => $rangePath.'.age', 'code' => 'invalid', 'message' => 'Range must be an object.'];
                } else {
                    $this->validateKeys($range['age'], ['low', 'high'], $rangePath.'.age', $errors);
                }
            }
        }
    }

    private function validateProfiles(
        array $resource,
        string $resourceType,
        string $path,
        ClinicalIntegration $integration,
        array &$errors,
    ): void {
        $profiles = data_get($resource, 'meta.profile', []);
        if ($profiles !== [] && (! is_array($profiles) || ! array_is_list($profiles))) {
            $errors[] = ['path' => $path.'.meta.profile', 'code' => 'invalid', 'message' => 'FHIR meta.profile must be an array.'];

            return;
        }
        foreach ((array) $profiles as $profile) {
            if (! is_string($profile) || filter_var($profile, FILTER_VALIDATE_URL) === false) {
                $errors[] = ['path' => $path.'.meta.profile', 'code' => 'invalid-uri', 'message' => 'Every declared FHIR profile must be an absolute URI.'];
            }
        }

        $requiredProfile = data_get($integration->mapping_rules ?? [], 'fhir.required_profiles.'.$resourceType);
        $allowedProfiles = array_values(array_filter(
            (array) data_get($integration->mapping_rules ?? [], 'fhir.allowed_profiles.'.$resourceType, []),
            'is_string',
        ));
        if (is_string($requiredProfile)) {
            $allowedProfiles[] = $requiredProfile;
        }
        $allowedProfiles = array_values(array_unique($allowedProfiles));

        foreach ((array) $profiles as $profile) {
            if (is_string($profile) && ! in_array($profile, $allowedProfiles, true)) {
                $errors[] = [
                    'path' => $path.'.meta.profile',
                    'code' => 'profile-not-allowed',
                    'message' => 'Declared profile is outside the integration profile allowlist.',
                ];
            }
        }
        if (is_string($requiredProfile) && ! in_array($requiredProfile, (array) $profiles, true)) {
            $errors[] = ['path' => $path.'.meta.profile', 'code' => 'required-profile', 'message' => 'The interface control document requires profile '.$requiredProfile.'.'];
        }
    }

    private function validateMeta(mixed $meta, string $path, array &$errors): void
    {
        if ($meta === null) {
            return;
        }
        if (! is_array($meta) || array_is_list($meta)) {
            $errors[] = ['path' => $path, 'code' => 'invalid', 'message' => 'FHIR meta must be an object.'];

            return;
        }
        $this->validateKeys($meta, ['profile'], $path, $errors);
    }

    private function validateCodeableConcept(mixed $concept, string $path, array &$errors, bool $requiredCoding = false): void
    {
        if (! is_array($concept) || array_is_list($concept)) {
            $errors[] = ['path' => $path, 'code' => 'invalid', 'message' => 'CodeableConcept must be an object.'];

            return;
        }
        $this->validateKeys($concept, ['coding'], $path, $errors);
        $coding = $concept['coding'] ?? [];
        if (! is_array($coding) || ! array_is_list($coding) || ($requiredCoding && $coding === [])) {
            $errors[] = ['path' => $path.'.coding', 'code' => 'required', 'message' => 'A controlled coding array is required.'];

            return;
        }
        foreach ($coding as $index => $code) {
            $codePath = $path.'.coding.'.$index;
            if (! is_array($code) || array_is_list($code)) {
                $errors[] = ['path' => $codePath, 'code' => 'invalid', 'message' => 'Coding must be an object.'];

                continue;
            }
            $this->validateKeys($code, ['system', 'version', 'code', 'userSelected'], $codePath, $errors);
            if ($requiredCoding && (! is_string($code['system'] ?? null) || ! is_string($code['code'] ?? null))) {
                $errors[] = ['path' => $codePath, 'code' => 'required', 'message' => 'Coding.system and Coding.code are required.'];
            }
        }
    }

    private function validateReference(
        mixed $reference,
        string $path,
        ClinicalIntegration $integration,
        array &$errors,
        bool $subjectReference,
    ): void {
        if (! is_array($reference) || array_is_list($reference)) {
            $errors[] = ['path' => $path, 'code' => 'invalid', 'message' => 'FHIR Reference must be an object.'];

            return;
        }
        $this->validateKeys($reference, ['reference', 'type'], $path, $errors);
        $value = $reference['reference'] ?? null;
        $tokenizedAllowed = (bool) data_get($integration->mapping_rules ?? [], 'fhir.allow_tokenized_subject_reference', false);
        if ($subjectReference
            && is_string($value)
            && preg_match('#^Patient/([A-Za-z0-9._:-]{1,100})$#', $value) === 1
            && $tokenizedAllowed) {
            return;
        }

        $errors[] = [
            'path' => $path.'.reference',
            'code' => $subjectReference ? 'identity-quarantine' : 'foreign-reference',
            'message' => $subjectReference
                ? 'Patient reference requires a contractually approved pseudonymous CLINIC subject token.'
                : 'Foreign FHIR references are not accepted by the controlled staging subset.',
        ];
    }

    private function validateQuantity(
        mixed $quantity,
        string $path,
        array &$errors,
        array &$warnings,
        bool $valueRequired,
    ): void {
        if (! is_array($quantity) || array_is_list($quantity)) {
            $errors[] = ['path' => $path, 'code' => 'invalid', 'message' => 'Quantity must be an object.'];

            return;
        }
        $this->validateKeys($quantity, ['value', 'comparator', 'unit', 'system', 'code'], $path, $errors);
        if ($valueRequired && ! is_numeric($quantity['value'] ?? null)) {
            $errors[] = ['path' => $path.'.value', 'code' => 'required', 'message' => 'Quantity value must be numeric.'];
        }
        if (($quantity['system'] ?? null) !== 'http://unitsofmeasure.org' || ! is_string($quantity['code'] ?? null)) {
            $warnings[] = ['path' => $path, 'code' => 'ucum-not-declared', 'message' => 'Quantity should declare a UCUM system and code.'];
        }
    }

    private function validateKeys(array $value, array $allowedKeys, string $path, array &$errors): void
    {
        foreach (array_keys($value) as $key) {
            if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                $errors[] = [
                    'path' => $path.'.'.$key,
                    'code' => 'element-not-allowed',
                    'message' => 'Element is outside the controlled local staging allowlist.',
                ];
            }
        }
    }

    private function validateIdentityAndReferences(array $value, string $path, array &$errors): void
    {
        foreach ($value as $key => $child) {
            $childPath = $path.'.'.$key;
            if (is_string($key) && in_array($key, self::QUARANTINED_ELEMENTS, true)) {
                $errors[] = [
                    'path' => $childPath,
                    'code' => 'identity-quarantine',
                    'message' => 'Direct identity or uncontrolled narrative is not accepted into reconciliation staging.',
                ];
            }
            if ($key === 'display' && preg_match('/\.performer\.\d+\.display$/', $childPath) === 1) {
                $errors[] = [
                    'path' => $childPath,
                    'code' => 'identity-quarantine',
                    'message' => 'Performer display text is not accepted into reconciliation staging.',
                ];
            }
            if ($key === 'reference' && ! str_ends_with($childPath, '.subject.reference')) {
                $errors[] = [
                    'path' => $childPath,
                    'code' => 'foreign-reference',
                    'message' => 'Only an approved pseudonymous subject reference is accepted.',
                ];
            }
            if (is_array($child)) {
                $this->validateIdentityAndReferences($child, $childPath, $errors);
            }
        }
    }

    private function observations(array $payload): array
    {
        return array_values(array_map(static function (array $resource): array {
            $coding = data_get($resource, 'code.coding.0', []);
            $quantity = $resource['valueQuantity'] ?? null;
            $value = is_array($quantity) ? ($quantity['value'] ?? null) : null;
            foreach (['valueInteger', 'valueDecimal', 'valueBoolean'] as $valueElement) {
                if ($value === null && array_key_exists($valueElement, $resource)) {
                    $value = $resource[$valueElement];
                }
            }

            return [
                'id' => $resource['id'] ?? null,
                'status' => $resource['status'] ?? null,
                'code_system' => is_array($coding) ? ($coding['system'] ?? null) : null,
                'code' => is_array($coding) ? ($coding['code'] ?? null) : null,
                'value' => $value,
                'unit_system' => is_array($quantity) ? ($quantity['system'] ?? null) : null,
                'unit_code' => is_array($quantity) ? ($quantity['code'] ?? null) : null,
                'effective_at' => $resource['effectiveDateTime'] ?? null,
            ];
        }, array_values(array_filter(
            $this->resources($payload),
            static fn (mixed $resource): bool => is_array($resource) && ($resource['resourceType'] ?? null) === 'Observation',
        ))));
    }

    private function subjectTokens(array $payload): array
    {
        $tokens = [];
        foreach ($this->resources($payload) as $resource) {
            if (($resource['resourceType'] ?? null) !== 'Observation') {
                continue;
            }
            $reference = data_get($resource, 'subject.reference');
            if (is_string($reference) && preg_match('#^Patient/([A-Za-z0-9._:-]{1,100})$#', $reference, $matches) === 1) {
                $tokens[] = $matches[1];
            }
        }

        return array_values(array_unique($tokens));
    }

    private function subjectBoundResourceCount(array $payload): int
    {
        return count(array_filter(
            $this->resources($payload),
            static fn (mixed $resource): bool => is_array($resource) && ($resource['resourceType'] ?? null) === 'Observation',
        ));
    }

    /** @return list<array> */
    private function resources(array $payload): array
    {
        if (($payload['resourceType'] ?? null) !== 'Bundle') {
            return [$payload];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $entry): mixed => is_array($entry) && is_array($entry['resource'] ?? null) ? $entry['resource'] : null,
            is_array($payload['entry'] ?? null) ? $payload['entry'] : [],
        ), 'is_array'));
    }
}
