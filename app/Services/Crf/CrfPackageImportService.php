<?php

namespace App\Services\Crf;

use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;
use Throwable;

class CrfPackageImportService
{
    public const FORMAT = 'clinic-crf-package.v1';

    public function __construct(private readonly CrfSchemaValidator $definitions) {}

    /**
     * @return array{
     *   format: string,
     *   definition: array,
     *   definition_for_storage: stdClass,
     *   form: ?array,
     *   provenance: ?array,
     *   package_sha256: string,
     *   definition_sha256: string,
     *   transport_definition_sha256: string,
     *   presentation_sha256: ?string,
     *   has_presentation: bool
     * }
     */
    public function decode(string $source): array
    {
        try {
            $document = json_decode($source, true, 128, JSON_THROW_ON_ERROR);
            $shape = json_decode($source, false, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->fail('package_file', 'Nieprawidłowy JSON: '.$exception->getMessage());
        }

        if (! is_array($document) || array_is_list($document)) {
            $this->fail('package_file', 'Importowany dokument musi być obiektem JSON.');
        }

        if (isset($document['version']) && in_array($document['version'], ['clinic-crf.v1', 'clinic-crf.v2'], true)) {
            $definition = $this->definitions->validateDefinition($document);
            $transportCanonical = ClinicCrfCanonicalJson::encode($shape);
            $transportHash = hash('sha256', $transportCanonical);

            return [
                'format' => (string) $document['version'],
                'definition' => $definition,
                'definition_for_storage' => $shape,
                'form' => null,
                'provenance' => null,
                'package_sha256' => $transportHash,
                'definition_sha256' => $transportHash,
                'transport_definition_sha256' => $transportHash,
                'presentation_sha256' => null,
                'has_presentation' => false,
            ];
        }

        $this->assertKeys($document, ['format', 'form', 'definition', 'presentation', 'provenance', 'integrity'], 'package_file');
        if (($document['format'] ?? null) !== self::FORMAT) {
            $this->fail('package_file', 'Obsługiwany jest pakiet clinic-crf-package.v1 albo surowa definicja clinic-crf.v1/v2.');
        }

        $form = $this->validateForm($document['form'] ?? null);
        $definition = $this->definitions->validateDefinition($this->objectArray($document['definition'] ?? null, 'definition'));
        if (($definition['version'] ?? null) !== 'clinic-crf.v2') {
            $this->fail('definition.version', 'Pakiet clinic-crf-package.v1 musi zawierać rdzeń clinic-crf.v2. Surowe v1 można zaimportować poza kopertą.');
        }
        $provenance = $this->validateProvenance($document['provenance'] ?? null);
        $presentationShape = $shape instanceof stdClass && property_exists($shape, 'presentation')
            ? $shape->presentation
            : null;
        $presentation = array_key_exists('presentation', $document)
            ? $this->validatePresentation($document['presentation'], $definition, $presentationShape)
            : null;

        $definitionShape = $shape instanceof stdClass ? ($shape->definition ?? null) : null;
        $transportDefinitionHash = hash('sha256', ClinicCrfCanonicalJson::encode($definitionShape));
        if (array_key_exists('integrity', $document)) {
            $integrity = $this->objectArray($document['integrity'], 'integrity');
            $this->assertKeys($integrity, ['definition_sha256'], 'integrity');
            if (array_key_exists('definition_sha256', $integrity)) {
                $provided = $this->requiredString($integrity['definition_sha256'], 'integrity.definition_sha256', 64);
                if (preg_match('/^[a-f0-9]{64}$/', $provided) !== 1 || ! hash_equals($transportDefinitionHash, $provided)) {
                    $this->fail('integrity.definition_sha256', 'Skrót SHA-256 definicji nie zgadza się z zawartością pliku.');
                }
            }
        }

        return [
            'format' => self::FORMAT,
            'definition' => $definition,
            'definition_for_storage' => $definitionShape,
            'form' => $form,
            'provenance' => $provenance,
            'package_sha256' => hash('sha256', ClinicCrfCanonicalJson::encode($shape)),
            'definition_sha256' => $transportDefinitionHash,
            'transport_definition_sha256' => $transportDefinitionHash,
            'presentation_sha256' => $presentation === null ? null : hash('sha256', ClinicCrfCanonicalJson::encode($presentationShape)),
            'has_presentation' => $presentation !== null,
        ];
    }

    private function validateForm(mixed $value): array
    {
        $form = $this->objectArray($value, 'form');
        $this->assertKeys($form, ['code', 'name', 'version', 'description'], 'form');
        $code = $this->requiredString($form['code'] ?? null, 'form.code', 60);
        if (preg_match('/^[A-Z][A-Z0-9_-]{0,59}$/', $code) !== 1) {
            $this->fail('form.code', 'Kod musi zaczynać się literą i zawierać wyłącznie A–Z, cyfry, _ lub -.');
        }
        $name = $this->requiredString($form['name'] ?? null, 'form.name', 255);
        $version = $form['version'] ?? null;
        if (! is_int($version) || $version < 1 || $version > 9007199254740991) {
            $this->fail('form.version', 'Wersja musi być dodatnią liczbą całkowitą.');
        }
        $description = $form['description'] ?? null;
        if (array_key_exists('description', $form) && (! is_string($description) || mb_strlen($description) > 4000)) {
            $this->fail('form.description', 'Opis może mieć maksymalnie 4000 znaków.');
        }

        return compact('code', 'name', 'version', 'description');
    }

    private function validateProvenance(mixed $value): array
    {
        $provenance = $this->objectArray($value, 'provenance');
        $this->assertKeys($provenance, ['generator', 'generator_version', 'exported_at'], 'provenance');
        $generator = $this->requiredString($provenance['generator'] ?? null, 'provenance.generator', 120);
        $generatorVersion = $this->requiredString($provenance['generator_version'] ?? null, 'provenance.generator_version', 60);
        $exportedAt = $this->requiredString($provenance['exported_at'] ?? null, 'provenance.exported_at', 80);
        try {
            new DateTimeImmutable($exportedAt);
        } catch (Throwable) {
            $this->fail('provenance.exported_at', 'Czas eksportu musi być datą ISO 8601.');
        }

        return [
            'generator' => $generator,
            'generator_version' => $generatorVersion,
            'exported_at' => $exportedAt,
        ];
    }

    private function validatePresentation(mixed $value, array $definition, mixed $shape): array
    {
        $this->assertPresentationObjectShapes($shape);
        $presentation = $this->objectArray($value, 'presentation');
        $this->assertKeys($presentation, ['default_locale', 'sections', 'fields'], 'presentation');
        $locale = $this->requiredString($presentation['default_locale'] ?? null, 'presentation.default_locale', 12);
        if (preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $locale) !== 1) {
            $this->fail('presentation.default_locale', 'Język musi mieć postać pl albo pl-PL.');
        }
        $sections = $presentation['sections'] ?? null;
        if (! is_array($sections) || ! array_is_list($sections) || $sections === [] || count($sections) > 100) {
            $this->fail('presentation.sections', 'Prezentacja wymaga od 1 do 100 sekcji.');
        }
        $paths = collect($definition['fields'])->pluck('path')->all();
        $optionsByPath = collect($definition['fields'])->mapWithKeys(fn (array $field): array => [
            $field['path'] => $field['options'] ?? [],
        ])->all();
        $sectionIds = [];
        $assigned = [];
        foreach ($sections as $index => $candidate) {
            $section = $this->objectArray($candidate, "presentation.sections.$index");
            $this->assertKeys($section, ['id', 'title', 'description', 'field_paths'], "presentation.sections.$index");
            $id = $this->requiredString($section['id'] ?? null, "presentation.sections.$index.id", 80);
            if (preg_match('/^[a-z][a-z0-9_-]{0,79}$/', $id) !== 1 || in_array($id, $sectionIds, true)) {
                $this->fail("presentation.sections.$index.id", 'Id sekcji ma nieprawidłowy format albo występuje więcej niż raz.');
            }
            $sectionIds[] = $id;
            $this->requiredString($section['title'] ?? null, "presentation.sections.$index.title", 500);
            if (array_key_exists('description', $section)
                && (! is_string($section['description']) || mb_strlen($section['description']) > 2000)) {
                $this->fail("presentation.sections.$index.description", 'Opis sekcji może mieć maksymalnie 2000 znaków.');
            }
            if (! isset($section['field_paths']) || ! is_array($section['field_paths']) || ! array_is_list($section['field_paths'])) {
                $this->fail("presentation.sections.$index.field_paths", 'Sekcja wymaga listy ścieżek pól.');
            }
            foreach ($section['field_paths'] as $fieldIndex => $path) {
                if (! is_string($path) || ! in_array($path, $paths, true) || in_array($path, $assigned, true)) {
                    $this->fail("presentation.sections.$index.field_paths.$fieldIndex", 'Ścieżka nie istnieje albo została przypisana do więcej niż jednej sekcji.');
                }
                $assigned[] = $path;
            }
        }

        $fields = $presentation['fields'] ?? [];
        if (! is_array($fields) || array_is_list($fields) && $fields !== []) {
            $this->fail('presentation.fields', 'Prezentacja pól musi być mapą obiektów.');
        }
        foreach ($fields as $path => $candidate) {
            if (! is_string($path) || ! in_array($path, $paths, true)) {
                $this->fail('presentation.fields', 'Prezentacja wskazuje nieistniejące pole.');
            }
            $field = $this->objectArray($candidate, "presentation.fields.$path");
            $this->assertKeys($field, ['help_text', 'placeholder', 'option_labels', 'width'], "presentation.fields.$path");
            foreach (['help_text', 'placeholder'] as $key) {
                if (array_key_exists($key, $field) && (! is_string($field[$key]) || mb_strlen($field[$key]) > 2000)) {
                    $this->fail("presentation.fields.$path.$key", 'Tekst może mieć maksymalnie 2000 znaków.');
                }
            }
            if (array_key_exists('width', $field) && ! in_array($field['width'], ['full', 'half'], true)) {
                $this->fail("presentation.fields.$path.width", 'Szerokość musi mieć wartość full albo half.');
            }
            if (array_key_exists('option_labels', $field)) {
                $labels = $field['option_labels'];
                if (! is_array($labels)) {
                    $this->fail("presentation.fields.$path.option_labels", 'Etykiety opcji muszą być mapą.');
                }
                foreach ($labels as $option => $label) {
                    $option = (string) $option;
                    if (! in_array($option, $optionsByPath[$path] ?? [], true)
                        || ! is_string($label) || trim($label) === '' || mb_strlen($label) > 500) {
                        $this->fail("presentation.fields.$path.option_labels", 'Etykieta musi wskazywać istniejącą opcję i zawierać tekst do 500 znaków.');
                    }
                }
            }
        }

        return $presentation;
    }

    private function assertPresentationObjectShapes(mixed $shape): void
    {
        if (! $shape instanceof stdClass) {
            $this->fail('presentation', 'Prezentacja musi być obiektem JSON.');
        }
        if (! property_exists($shape, 'fields')) {
            return;
        }
        if (! $shape->fields instanceof stdClass) {
            $this->fail('presentation.fields', 'Prezentacja pól musi być mapą obiektów.');
        }
        foreach ($shape->fields as $path => $field) {
            if (! $field instanceof stdClass) {
                $this->fail("presentation.fields.$path", 'Prezentacja pola musi być obiektem JSON.');
            }
            if (property_exists($field, 'option_labels') && ! $field->option_labels instanceof stdClass) {
                $this->fail("presentation.fields.$path.option_labels", 'Etykiety opcji muszą być mapą.');
            }
        }
    }

    private function objectArray(mixed $value, string $key): array
    {
        if (! is_array($value) || array_is_list($value)) {
            $this->fail($key, 'Wymagany jest obiekt JSON.');
        }

        return $value;
    }

    private function assertKeys(array $value, array $allowed, string $key): void
    {
        $unknown = array_values(array_diff(array_keys($value), $allowed));
        if ($unknown !== []) {
            $this->fail($key, 'Nieobsługiwane elementy: '.implode(', ', $unknown).'.');
        }
    }

    private function requiredString(mixed $value, string $key, int $max): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            $this->fail($key, "Wymagany jest niepusty tekst do $max znaków.");
        }

        return $value;
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
