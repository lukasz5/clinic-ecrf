<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\CrfForm;
use App\Models\Study;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Crf\ClinicCrfCanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class CrfPackageImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_studio_package_is_revalidated_audited_and_created_as_draft_before_independent_publication(): void
    {
        config()->set('clinic.release.require_independent_approval', true);
        $tenant = $this->tenant('Studio Import', 'studio-import');
        $maker = $this->user($tenant, 'maker@example.test');
        $checker = $this->user($tenant, 'checker@example.test');
        $study = $this->study($tenant, $maker);
        $definition = $this->definition();
        $package = $this->package($definition);

        $this->actingAs($maker)->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent('baseline.clinic-crf.json', json_encode($package, JSON_THROW_ON_ERROR)),
        ])->assertRedirect()->assertSessionHas('status');

        $form = CrfForm::query()->sole();
        $this->assertSame('BASELINE', $form->code);
        $this->assertSame('Wizyta bazowa', $form->name);
        $this->assertSame('draft', $form->status);
        $this->assertSame($definition, $form->schema_definition);
        $this->assertSame(hash('sha256', ClinicCrfCanonicalJson::encode($form->schemaDefinitionDocument())), $form->schema_sha256);

        $audit = AuditEvent::query()->where('event_type', 'crf.definition_imported')->sole();
        $this->assertSame('clinic-crf-package.v1', $audit->payload['format']);
        $this->assertSame('clinic-ecrf-maker', $audit->payload['generator']);
        $this->assertTrue($audit->payload['presentation_retained_in_studio_only']);
        $this->assertArrayNotHasKey('definition', $audit->payload);
        $this->actingAs($maker)->get(route('studies.show', $study))
            ->assertOk()->assertSee('Import z bezpłatnego eCRF Studio')
            ->assertSee('clinic-crf.v2 (tryb zaawansowany)');

        $this->actingAs($maker)->postJson(route('forms.publish', $form))
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->post(route('forms.publish', $form))->assertRedirect();
        $this->assertSame('published', $form->fresh()->status);
    }

    public function test_import_rejects_changed_integrity_hash_and_does_not_create_a_form(): void
    {
        $tenant = $this->tenant('Bad Hash', 'bad-hash');
        $maker = $this->user($tenant, 'maker-hash@example.test');
        $study = $this->study($tenant, $maker);
        $package = $this->package($this->definition());
        $package['integrity']['definition_sha256'] = str_repeat('b', 64);

        $this->actingAs($maker)->from(route('studies.show', $study))->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent('tampered.json', json_encode($package, JSON_THROW_ON_ERROR)),
        ])->assertRedirect(route('studies.show', $study))->assertSessionHasErrors('integrity.definition_sha256');

        $this->assertDatabaseCount('crf_forms', 0);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'crf.definition_imported']);
    }

    public function test_import_rejects_a_form_version_outside_the_interoperable_integer_range(): void
    {
        $tenant = $this->tenant('Unsafe Version', 'unsafe-version');
        $maker = $this->user($tenant, 'unsafe-version@example.test');
        $study = $this->study($tenant, $maker);
        $package = $this->package($this->definition());
        $package['form']['version'] = 9007199254740992;

        $this->actingAs($maker)->withHeader('Accept', 'application/json')->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent(
                'unsafe-version.json',
                json_encode($package, JSON_THROW_ON_ERROR),
            ),
        ])->assertUnprocessable()->assertJsonValidationErrors('form.version');

        $this->assertDatabaseCount('crf_forms', 0);
    }

    public function test_import_rejects_an_explicitly_null_integrity_hash_with_422(): void
    {
        $tenant = $this->tenant('Null Hash', 'null-hash');
        $maker = $this->user($tenant, 'null-hash@example.test');
        $study = $this->study($tenant, $maker);
        $package = $this->package($this->definition());
        $package['integrity']['definition_sha256'] = null;

        $this->actingAs($maker)->withHeader('Accept', 'application/json')->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent(
                'null-hash.json',
                json_encode($package, JSON_THROW_ON_ERROR),
            ),
        ])->assertUnprocessable()->assertJsonValidationErrors('integrity.definition_sha256');

        $this->assertDatabaseCount('crf_forms', 0);
    }

    public function test_import_rejects_explicit_nulls_for_optional_text_and_presentation_properties(): void
    {
        $tenant = $this->tenant('Null Optionals', 'null-optionals');
        $maker = $this->user($tenant, 'null-optionals@example.test');
        $study = $this->study($tenant, $maker);
        $mutations = [
            'form.description' => function (array &$package): void {
                $package['form']['description'] = null;
            },
            'presentation.sections.0.description' => function (array &$package): void {
                $package['presentation']['sections'][0]['description'] = null;
            },
            'presentation.fields.vitals.systolic.help_text' => function (array &$package): void {
                $package['presentation']['fields']['vitals.systolic'] = ['help_text' => null];
            },
            'presentation.fields.vitals.systolic.placeholder' => function (array &$package): void {
                $package['presentation']['fields']['vitals.systolic'] = ['placeholder' => null];
            },
            'presentation.fields.vitals.systolic.width' => function (array &$package): void {
                $package['presentation']['fields']['vitals.systolic'] = ['width' => null];
            },
            'presentation.fields.vitals.systolic.option_labels' => function (array &$package): void {
                $package['presentation']['fields']['vitals.systolic'] = ['option_labels' => null];
            },
        ];

        foreach ($mutations as $errorKey => $mutate) {
            $package = $this->package($this->definition());
            $mutate($package);
            $this->actingAs($maker)->withHeader('Accept', 'application/json')->post(route('studies.forms.import', $study), [
                'package_file' => UploadedFile::fake()->createWithContent(
                    'null-optional.json',
                    json_encode($package, JSON_THROW_ON_ERROR),
                ),
            ])->assertUnprocessable()->assertJsonValidationErrors($errorKey);
        }

        $this->assertDatabaseCount('crf_forms', 0);
    }

    public function test_legacy_raw_definition_can_be_imported_with_explicit_form_metadata(): void
    {
        $tenant = $this->tenant('Legacy', 'legacy-import');
        $maker = $this->user($tenant, 'legacy@example.test');
        $study = $this->study($tenant, $maker);
        $definition = [
            'version' => 'clinic-crf.v1',
            'fields' => [[
                'path' => 'eligible', 'label' => 'Kryteria spełnione', 'type' => 'boolean', 'required' => true, 'source' => 'site',
            ]],
        ];

        $this->actingAs($maker)->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent('legacy.json', json_encode($definition, JSON_THROW_ON_ERROR)),
            'code' => 'legacy_form',
            'name' => 'Import historyczny',
            'version' => 3,
        ])->assertRedirect()->assertSessionHas('status');

        $form = CrfForm::query()->sole();
        $this->assertSame('LEGACY_FORM', $form->code);
        $this->assertSame(3, $form->version);
        $this->assertSame('clinic-crf.v1', $form->schema_definition['version']);
        $this->assertSame('draft', $form->status);
    }

    public function test_import_is_tenant_scoped_and_publication_rechecks_stored_hash(): void
    {
        $tenantA = $this->tenant('Tenant A', 'package-tenant-a');
        $tenantB = $this->tenant('Tenant B', 'package-tenant-b');
        $makerA = $this->user($tenantA, 'a@example.test');
        $checkerA = $this->user($tenantA, 'a-checker@example.test');
        $adminB = $this->user($tenantB, 'b@example.test');
        $study = $this->study($tenantA, $makerA);
        $packageJson = json_encode($this->package($this->definition()), JSON_THROW_ON_ERROR);

        $this->actingAs($adminB)->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent('cross-tenant.json', $packageJson),
        ])->assertNotFound();
        $this->assertDatabaseCount('crf_forms', 0);

        $this->actingAs($makerA)->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent('valid.json', $packageJson),
        ])->assertRedirect();
        $form = CrfForm::query()->sole();
        $form->update(['schema_sha256' => str_repeat('0', 64)]);

        $this->actingAs($checkerA)->postJson(route('forms.publish', $form))
            ->assertUnprocessable()->assertJsonValidationErrors('schema_definition');
        $this->assertSame('draft', $form->fresh()->status);
    }

    public function test_import_accepts_shared_numeric_hashes_and_numeric_string_option_labels(): void
    {
        config()->set('clinic.release.require_independent_approval', true);
        $tenant = $this->tenant('Numeric contract', 'numeric-contract');
        $maker = $this->user($tenant, 'numeric@example.test');
        $checker = $this->user($tenant, 'numeric-checker@example.test');
        $study = $this->study($tenant, $maker);
        $labels = new \stdClass;
        $labels->{'0'} = 'Zero';
        $labels->{'1'} = 'One';
        $definition = [
            'version' => 'clinic-crf.v2',
            'fields' => [[
                'path' => 'threshold',
                'label' => 'Threshold',
                'type' => 'number',
                'min' => 1.0e-7,
                'terminology' => new \stdClass,
            ], [
                'path' => 'grade',
                'label' => 'Grade',
                'type' => 'choice',
                'options' => ['0', '1'],
                'terminology' => $labels,
            ]],
            'rules' => [],
        ];
        $package = $this->package($definition);
        $package['form'] = ['code' => 'NUMERIC', 'name' => 'Numeric form', 'version' => 1];
        $package['presentation'] = [
            'default_locale' => 'pl',
            'sections' => [[
                'id' => 'general',
                'title' => 'General',
                'field_paths' => ['threshold', 'grade'],
            ]],
            'fields' => [
                'grade' => ['option_labels' => $labels],
            ],
        ];
        $shape = json_decode(json_encode($definition, JSON_THROW_ON_ERROR), false, 128, JSON_THROW_ON_ERROR);
        $package['integrity']['definition_sha256'] = hash('sha256', ClinicCrfCanonicalJson::encode($shape));

        $this->actingAs($maker)->post(route('studies.forms.import', $study), [
            'package_file' => UploadedFile::fake()->createWithContent(
                'numeric.clinic-crf.json',
                json_encode($package, JSON_THROW_ON_ERROR),
            ),
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $form = CrfForm::query()->sole();
        $this->assertSame('NUMERIC', $form->code);
        $this->assertSame(1.0e-7, $form->schema_definition['fields'][0]['min']);
        $storedDocument = $form->schemaDefinitionDocument();
        $this->assertInstanceOf(\stdClass::class, $storedDocument->fields[0]->terminology);
        $this->assertSame([], get_object_vars($storedDocument->fields[0]->terminology));
        $this->assertInstanceOf(\stdClass::class, $storedDocument->fields[1]->terminology);
        $this->assertSame('Zero', $storedDocument->fields[1]->terminology->{'0'});
        $this->assertSame('One', $storedDocument->fields[1]->terminology->{'1'});
        $this->assertInstanceOf(\stdClass::class, $form->schema_definition['fields'][0]['terminology']);
        $this->assertInstanceOf(\stdClass::class, $form->schema_definition['fields'][1]['terminology']);
        $operationalJson = json_encode($form->schema_definition, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"terminology":{}', $operationalJson);
        $this->assertStringContainsString('"terminology":{"0":"Zero","1":"One"}', $operationalJson);
        $this->assertSame(hash('sha256', ClinicCrfCanonicalJson::encode($storedDocument)), $form->schema_sha256);
        $this->actingAs($checker)->post(route('forms.publish', $form))->assertRedirect();
        $this->assertSame('published', $form->fresh()->status);
    }

    public function test_publication_accepts_a_legacy_canonical_hash_for_existing_drafts(): void
    {
        config()->set('clinic.release.require_independent_approval', true);
        $tenant = $this->tenant('Legacy hash', 'legacy-hash');
        $maker = $this->user($tenant, 'legacy-hash-maker@example.test');
        $checker = $this->user($tenant, 'legacy-hash-checker@example.test');
        $study = $this->study($tenant, $maker);
        $definition = $this->definition();
        $form = $study->forms()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'LEGACY_HASH',
            'name' => 'Legacy hash draft',
            'version' => 1,
            'status' => 'draft',
            'schema_definition' => $definition,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($definition)),
            'created_by' => $maker->id,
        ]);

        $this->actingAs($checker)->post(route('forms.publish', $form))->assertRedirect();

        $this->assertSame('published', $form->fresh()->status);
    }

    private function definition(): array
    {
        return [
            'version' => 'clinic-crf.v2',
            'fields' => [
                ['path' => 'vitals.systolic', 'label' => 'Ciśnienie skurczowe', 'type' => 'integer', 'required' => true, 'min' => 40, 'max' => 300, 'unit' => 'mm[Hg]', 'source' => 'site'],
                ['path' => 'vitals.diastolic', 'label' => 'Ciśnienie rozkurczowe', 'type' => 'integer', 'required' => true, 'min' => 20, 'max' => 200, 'unit' => 'mm[Hg]', 'source' => 'site'],
                ['path' => 'vitals.comment', 'label' => 'Komentarz do wartości skrajnej', 'type' => 'text', 'source' => 'site',
                    'visible_when' => ['field' => 'vitals.systolic', 'operator' => 'gt', 'value' => 200],
                    'required_when' => ['field' => 'vitals.systolic', 'operator' => 'gt', 'value' => 200]],
            ],
            'rules' => [[
                'id' => 'blood-pressure-order',
                'path' => 'vitals.systolic',
                'message' => 'Skurczowe musi być większe od rozkurczowego.',
                'when' => ['all' => [
                    ['field' => 'vitals.systolic', 'operator' => 'present'],
                    ['field' => 'vitals.diastolic', 'operator' => 'present'],
                ]],
                'assert' => ['field' => 'vitals.systolic', 'operator' => 'gt', 'compare_field' => 'vitals.diastolic'],
            ]],
        ];
    }

    private function package(array $definition): array
    {
        $definitionShape = json_decode(json_encode($definition, JSON_THROW_ON_ERROR), false, 128, JSON_THROW_ON_ERROR);

        return [
            'format' => 'clinic-crf-package.v1',
            'form' => ['code' => 'BASELINE', 'name' => 'Wizyta bazowa', 'version' => 1],
            'definition' => $definition,
            'presentation' => [
                'default_locale' => 'pl',
                'sections' => [[
                    'id' => 'vitals', 'title' => 'Parametry życiowe',
                    'field_paths' => ['vitals.systolic', 'vitals.diastolic', 'vitals.comment'],
                ]],
            ],
            'provenance' => [
                'generator' => 'clinic-ecrf-maker',
                'generator_version' => '0.1.0',
                'exported_at' => '2026-07-13T12:00:00Z',
            ],
            'integrity' => ['definition_sha256' => hash('sha256', ClinicCrfCanonicalJson::encode($definitionShape))],
        ];
    }

    private function tenant(string $name, string $slug): Tenant
    {
        return Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => $name, 'slug' => $slug, 'status' => 'active',
        ]);
    }

    private function user(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }

    private function study(Tenant $tenant, User $creator): Study
    {
        return Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'STUDIO-'.Str::upper(Str::random(5)),
            'protocol_number' => 'PROT-'.Str::upper(Str::random(6)),
            'title' => 'Studio import study', 'sponsor_name' => 'Synthetic sponsor',
            'status' => 'draft', 'created_by' => $creator->id,
        ]);
    }
}
