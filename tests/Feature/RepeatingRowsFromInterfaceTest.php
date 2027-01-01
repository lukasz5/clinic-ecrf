<?php

namespace Tests\Feature;

use App\Enums\FormStatus;
use App\Models\ClinicalExport;
use App\Models\CrfRepeatingGroupRow;
use App\Models\DataQuery;
use App\Models\DataReviewMark;
use App\Models\Study;
use App\Services\Crf\CrfSchemaValidator;
use App\Services\DataManagement\CdiscOdmExportService;
use App\Services\DataManagement\ClinicalExportSnapshotBuilder;
use App\Support\CrfFieldCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\AssertsAccessibleMarkup;
use Tests\Concerns\CompletesParticipants;
use Tests\Concerns\ReleasesStudy;
use Tests\Concerns\SubmitsRenderedForms;
use Tests\TestCase;

class RepeatingRowsFromInterfaceTest extends TestCase
{
    use AssertsAccessibleMarkup;
    use CompletesParticipants;
    use RefreshDatabase;
    use ReleasesStudy;
    use SubmitsRenderedForms;

    private const ADD = '#/groups/medications/rows$#';

    protected function setUp(): void
    {
        parent::setUp();
        // phpunit.xml relaxes this gate; a real installation keeps it on.
        config(['clinic.release.require_active_study_build' => true]);
    }

    public function test_a_medication_list_goes_from_the_screen_to_signature_lock_and_export(): void
    {
        $study = $this->studyWithMedications();
        $page = $this->enrol($study);
        $form = $this->form($page, 'V1');
        $this->actingAs($this->investigator)->get($page)->assertSee('Leki towarzyszące')->assertSee('Tabela nie ma jeszcze wierszy.');

        // The first row opens the record, so it needs no reason; later ones do.
        $this->submitForm($this->investigator, $page, self::ADD, [
            'fields[0][value]' => 'Metformina', 'fields[1][value]' => '500.5', 'fields[2][partial_year]' => '2024', 'fields[2][partial_month]' => '3',
            'fields[3][value]' => '0',
        ])->assertSessionHasNoErrors()->assertRedirect($page."#tabela-{$form->id}-medications");
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}$#", ['fields[0][value]' => 'tak', 'reason' => 'Uzupełnienie formularza'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, self::ADD, [
            'fields[0][value]' => 'Ramipryl', 'fields[1][value]' => '-5', 'fields[2][missing_code]' => 'unknown', 'fields[3][value]' => '1',
            'reason' => 'Kolejny wpis z dokumentacji źródłowej',
        ])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, self::ADD, [
            'fields[0][value]' => 'Lek wpisany omyłkowo', 'fields[1][value]' => '1', 'reason' => 'Kolejny wpis z dokumentacji źródłowej',
        ])->assertSessionHasNoErrors();

        [$first, $second, $third] = CrfRepeatingGroupRow::query()->orderBy('position')->get();
        $this->assertSame(['name' => 'Metformina', 'dose' => 500.5, 'started' => ['year' => 2024, 'month' => 3], 'ongoing' => false], $first->data);
        $this->assertSame(['name' => 'Ramipryl', 'dose' => -5, 'started' => ['__missing' => ['code' => 'unknown']], 'ongoing' => true], $second->data);

        // A row with an impossible dose stays saved, is explained on the screen and stops the completion.
        $screen = $this->actingAs($this->investigator)->get($page)
            ->assertSee('Leki towarzyszące, wiersz 2: Dawka:')->assertSee('Brak danych: Nieznane')->assertSee('2024-03')
            ->assertDontSee("medications.{$second->uuid}.dose:");
        $this->assertAccessiblePage($screen->getContent());
        $complete = "#/form-instances/{$form->id}/complete$#";
        $this->submitForm($this->investigator, $page, $complete)->assertSessionHasErrors('data');

        $this->submitForm($this->investigator, $page, "#/repeating-group-rows/{$second->id}$#", ['fields[1][value]' => '5', 'reason' => 'Dawka z karty informacyjnej'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, "#/repeating-group-rows/{$third->id}/tombstone$#", ['reason' => 'Lek innego uczestnika'])->assertSessionHasNoErrors();
        $this->actingAs($this->investigator)->get($page)->assertSee('Usunięte wiersze (1)')->assertSee('Lek innego uczestnika')->assertSee('Wiersze: 2');
        $this->assertSame(505.5, $form->fresh()->data['total_dose']);

        $this->submitForm($this->investigator, $page, $complete)->assertSessionHasNoErrors();
        $this->signAndLock($page, $form);
        $this->actingAs($this->investigator)->get($page)->assertSee('Ramipryl')->assertDontSee('Dodaj wiersz')->assertDontSee('Popraw lub usuń wiersz');
        $this->actingAs($this->investigator)->post("/form-instances/{$form->id}/groups/medications/rows", [
            'data' => ['name' => 'Po blokadzie'], 'expected_instance_revision' => $form->fresh()->revision, 'reason' => 'Próba po blokadzie',
        ])->assertSessionHasErrors();

        $this->assertExportsKeepRows($study, $first, $second, $third);
    }

    public function test_rejected_input_returns_to_the_same_row_and_a_stale_row_does_not_overwrite_a_newer_one(): void
    {
        $page = $this->enrol($this->studyWithMedications());
        $form = $this->form($page, 'V1');

        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Zachowana nazwa', 'fields[1][value]' => 'pięć'])
            ->assertSessionHasErrors('fields.1.value');
        $this->followingRedirects()->actingAs($this->investigator)->from($page)->post("/form-instances/{$form->id}/groups/medications/rows", [
            'crf_row_form' => "tabela-{$form->id}-medications-nowy", 'expected_instance_revision' => 0,
            'fields' => [['path' => 'name', 'value' => 'Zachowana nazwa'], ['path' => 'dose', 'value' => 'pięć']],
        ])->assertSee('value="Zachowana nazwa"', false)->assertSee('value="pięć"', false);
        $this->actingAs($this->investigator)->post("/form-instances/{$form->id}/groups/medications/rows", [
            'expected_instance_revision' => 0, 'fields' => [['path' => 'name', 'value' => '']],
        ])->assertSessionHasErrors('fields');
        $this->assertSame(0, CrfRepeatingGroupRow::query()->count());

        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Metformina', 'fields[1][value]' => '500'])->assertSessionHasNoErrors();
        $row = CrfRepeatingGroupRow::query()->sole();
        $this->submitForm($this->investigator, $page, "#/repeating-group-rows/{$row->id}$#", ['fields[1][value]' => '850', 'reason' => 'Korekta dawki'])->assertSessionHasNoErrors();

        $stale = [
            '_method' => 'PUT', 'crf_row_form' => "tabela-{$form->id}-medications-{$row->id}", 'expected_row_revision' => 1, 'expected_instance_revision' => 1,
            'fields' => [['path' => 'name', 'value' => 'Stara karta'], ['path' => 'dose', 'value' => '1']], 'reason' => 'Nieaktualna karta przeglądarki',
        ];
        $this->followingRedirects()->actingAs($this->investigator)->from($page)->post("/repeating-group-rows/{$row->id}", $stale)
            ->assertSee('zmieniony w innej sesji')->assertDontSee('Stara karta');
        $this->assertSame(['name' => 'Metformina', 'dose' => 850], $row->fresh()->data);
    }

    public function test_the_table_keeps_its_limits_and_the_same_rules_as_the_rest_of_the_form(): void
    {
        $study = $this->studyWithMedications(['max_rows' => 1], ['V1', 'V2']);
        $page = $this->enrol($study);
        $form = $this->form($page, 'V1');
        $this->assertFalse($this->hasForm($this->monitor, $page, self::ADD), 'Monitor czyta tabelę, ale jej nie wypełnia.');
        $this->assertFalse($this->hasForm($this->manager, $page, '#/repeating-group-rows/#'));

        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Metformina', 'fields[1][value]' => '500'])->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($this->investigator, $page, "#/form-instances/{$form->id}/groups/#"));
        $this->actingAs($this->investigator)->get($page)->assertSee('Tabela ma już największą dozwoloną liczbę wierszy.');
        $this->actingAs($this->investigator)->post("/form-instances/{$form->id}/groups/medications/rows", [
            'data' => ['name' => 'Drugi'], 'expected_instance_revision' => 1, 'reason' => 'Próba ponad limit',
        ])->assertSessionHasErrors('group_path');
        $this->actingAs($this->monitor)->post("/form-instances/{$form->id}/groups/medications/rows", ['data' => ['name' => 'X'], 'expected_instance_revision' => 1])->assertForbidden();

        // A form declared as not to be filled refuses rows as it refuses fields.
        $other = $this->form($page, 'V2');
        $this->submitForm($this->investigator, $page, "#/visit-expectations/{$other->expectation->id}/status$#", ['reason_text' => 'Badanie nie dotyczy tej grupy'])->assertSessionHasNoErrors();
        $this->actingAs($this->investigator)->post("/form-instances/{$other->id}/groups/medications/rows", ['data' => ['name' => 'X'], 'expected_instance_revision' => 0])
            ->assertSessionHasErrors('expectation');

        $this->submitForm($this->investigator, $page, '#/consents$#', ['status' => 'withdrawn'])->assertSessionHasNoErrors();
        $this->actingAs($this->investigator)->get($page)->assertSee('Metformina')->assertDontSee('Popraw lub usuń wiersz');
        $this->assertSame(1, CrfRepeatingGroupRow::query()->count());
    }

    public function test_a_monitor_can_question_and_verify_one_field_of_one_row(): void
    {
        $study = $this->studyWithMedications();
        $page = $this->enrol($study);
        $form = $this->form($page, 'V1');
        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Metformina', 'fields[1][value]' => '500'])->assertSessionHasNoErrors();
        $row = CrfRepeatingGroupRow::query()->sole();
        $path = "medications.{$row->uuid}.dose";

        $this->submitForm($this->monitor, $page, "#/form-instances/{$form->id}/queries$#", ['field_path' => $path, 'question' => 'Proszę potwierdzić dawkę w źródle'])->assertSessionHasNoErrors();
        $query = DataQuery::query()->sole();
        $this->assertSame($path, $query->field_path);
        $this->assertSame(500, CrfFieldCatalog::value($form->fresh(), $path));
        $this->submitForm($this->monitor, $page, "#/form-instances/{$form->id}/queries$#", ['field_path' => 'medications', 'question' => 'Czy lista leków jest kompletna?'])->assertSessionHasNoErrors();
        $this->submitForm($this->monitor, $page, "#/form-instances/{$form->id}/reviews$#", ['field_path' => $path])->assertSessionHasNoErrors();
        $this->assertSame($path, DataReviewMark::query()->sole()->field_path);
        $this->actingAs($this->investigator)->get($page)->assertSee('Leki towarzyszące, wiersz 1: Dawka')->assertSee('Leki towarzyszące (cała tabela)');
        $this->actingAs($this->manager)->get("/studies/{$study->id}/data-management")->assertSee('Leki towarzyszące, wiersz 1: Dawka');

        // The question survives the deletion, but a deleted row takes no new ones.
        $this->submitForm($this->investigator, $page, "#/repeating-group-rows/{$row->id}/tombstone$#", ['reason' => 'Wpis omyłkowy'])->assertSessionHasNoErrors();
        $this->assertSame('invalidated', DataReviewMark::query()->sole()->status);
        $this->actingAs($this->investigator)->get($page)->assertSee('Leki towarzyszące, wiersz 1: Dawka');
        $this->actingAs($this->monitor)->post("/form-instances/{$form->id}/queries", ['field_path' => "medications.{$row->uuid}.name", 'question' => 'Pytanie do usuniętego wiersza'])
            ->assertSessionHasErrors('field_path');
    }

    public function test_a_definition_with_colliding_table_paths_is_refused(): void
    {
        $field = fn (string $path): array => ['path' => $path, 'label' => $path, 'type' => 'string'];
        foreach ([
            'groups.0.path' => ['fields' => [$field('meds.note')], 'groups' => [['path' => 'meds', 'label' => 'Leki', 'fields' => [$field('name')]]]],
            'groups.0.fields' => ['fields' => [$field('note')], 'groups' => [['path' => 'meds', 'label' => 'Leki', 'fields' => [$field('name'), $field('name.inn')]]]],
        ] as $key => $schema) {
            try {
                app(CrfSchemaValidator::class)->validateDefinition(['version' => 'clinic-crf.v3', ...$schema]);
                $this->fail("Definicja powinna zostać odrzucona: {$key}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($key, $exception->errors());
            }
        }
    }

    public function test_choice_lists_may_repeat_between_columns_but_names_must_fit_the_database(): void
    {
        $validator = app(CrfSchemaValidator::class);
        $schema = fn (string $path, array $first, string $name = 'first'): array => [
            'version' => 'clinic-crf.v3', 'fields' => [['path' => 'note', 'label' => 'Uwaga', 'type' => 'string']],
            'groups' => [['path' => $path, 'label' => 'Tabela', 'fields' => [
                ['path' => $name, 'label' => 'A', 'type' => 'choice', 'options' => $first, 'missing_codes' => ['unknown']],
                ['path' => 'second', 'label' => 'B', 'type' => 'choice', 'options' => ['tak', 'nie'], 'missing_codes' => ['unknown']],
            ]]],
        ];
        $this->assertIsArray($validator->validateDefinition($schema('meds', ['tak', 'nie'])));
        foreach ([
            'groups.0.fields.0.options' => $schema('meds', ['tak', 'tak']),
            'groups.0.fields' => $schema(str_repeat('a', 83), ['tak'], str_repeat('b', 60)),
        ] as $key => $refused) {
            try {
                $validator->validateDefinition($refused);
                $this->fail("Definicja powinna zostać odrzucona: {$key}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($key, $exception->errors());
            }
        }
    }

    public function test_totals_stay_true_for_decimals_zero_and_missing_data(): void
    {
        $study = $this->studyWithMedications(dose: ['missing_codes' => ['unknown']]);
        $page = $this->enrol($study);
        $form = $this->form($page, 'V1');
        $reason = ['reason' => 'Kolejny wpis z dokumentacji źródłowej'];
        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Pierwszy', 'fields[1][value]' => '0.5'])->assertSessionHasNoErrors();
        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Drugi', 'fields[1][value]' => '1.5', ...$reason])->assertSessionHasNoErrors();
        $this->assertSame(2, $form->fresh()->data['total_dose']);
        $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => 'Placebo', 'fields[1][value]' => '0', ...$reason])->assertSessionHasNoErrors();
        $this->assertMatchesRegularExpression('#<td>Placebo</td>\s*<td>0</td>#', (string) $this->actingAs($this->investigator)->get($page)->getContent());

        // The script lifts the requirement once a code is chosen, so this row is posted the way the browser sends it.
        $unknown = fn (array $started): array => ['fields' => [
            ['path' => 'name', 'value' => 'Nieznana dawka'], ['path' => 'dose', 'missing_code' => 'unknown'], ['path' => 'started', ...$started],
        ], ...$reason];
        $this->actingAs($this->investigator)->post("/form-instances/{$form->id}/groups/medications/rows", [
            ...$unknown(['partial_year' => '2024', 'partial_day' => '5']), 'expected_instance_revision' => $form->fresh()->revision,
        ])->assertSessionHasNoErrors();
        $this->assertNull($form->fresh()->data['total_dose']);
        $this->actingAs($this->investigator)->get($page)->assertSee('2024-??-05');
        $last = CrfRepeatingGroupRow::query()->orderByDesc('position')->firstOrFail();
        $this->actingAs($this->investigator)->put("/repeating-group-rows/{$last->id}", [
            ...$unknown(['partial_year' => '2024', 'partial_month' => '6', 'partial_day' => '5']), 'expected_row_revision' => 1, 'expected_instance_revision' => $form->fresh()->revision,
        ])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('total_dose', $form->fresh()->validation_errors ?? []);

        $snapshot = app(ClinicalExportSnapshotBuilder::class)->build($this->export($study));
        $odm = simplexml_load_string(app(CdiscOdmExportService::class)->toXml($snapshot['clinical_data']));
        $odm->registerXPathNamespace('odm', 'http://www.cdisc.org/ns/odm/v1.3');
        $this->assertCount(1, $odm->xpath("//odm:ItemData[@ItemOID='IT.BASELINE.V1.G.medications.dose' and @IsNull='Yes' and not(@Value)]"));
    }

    public function test_an_untouched_time_keeps_its_seconds_and_a_refusal_leads_back_to_the_table(): void
    {
        $page = $this->enrol($this->studyWithMedications(moreFields: [['path' => 'taken_at', 'type' => 'datetime', 'label' => 'Przyjęto']]));
        $form = $this->form($page, 'V1');
        $url = "/form-instances/{$form->id}/groups/medications/rows";
        $this->actingAs($this->investigator)->postJson($url, [
            'data' => ['name' => 'Metformina', 'dose' => 2.0, 'taken_at' => '2026-03-01T08:15:42+01:00'], 'expected_instance_revision' => 0,
        ])->assertCreated();
        $row = CrfRepeatingGroupRow::query()->sole();
        $this->submitForm($this->investigator, $page, "#/repeating-group-rows/{$row->id}$#", ['fields[1][value]' => '3', 'reason' => 'Korekta dawki'])->assertSessionHasNoErrors();
        $this->assertSame('2026-03-01T08:15:42+01:00', $row->fresh()->data['taken_at']);

        // A double click sends the same version twice; the second one is refused next to the table.
        $again = [
            'crf_row_form' => "tabela-{$form->id}-medications-nowy", 'expected_instance_revision' => 1, 'reason' => 'Kolejny wpis',
            'fields' => [['path' => 'name', 'value' => 'Ramipryl'], ['path' => 'dose', 'value' => '5']],
        ];
        $this->actingAs($this->investigator)->from($page)->post($url, $again)->assertRedirect($page."#tabela-{$form->id}-medications");
        $html = (string) $this->actingAs($this->investigator)->get($page)->getContent();
        $section = substr($html, (int) strpos($html, "<section id=\"tabela-{$form->id}-medications\""));
        $this->assertStringContainsString('zmieniony w innej sesji', substr($section, 0, 2000));
        $this->assertStringContainsString('data-crf-restored', $section);
    }

    public function test_the_answer_returns_to_the_edited_participant_although_another_one_was_opened_later(): void
    {
        $study = $this->studyWithMedications();
        [$page, $other] = [$this->enrol($study), $this->enrol($study)];
        $form = $this->form($page, 'V1');
        $url = "/form-instances/{$form->id}/groups/medications/rows";
        $row = ['data' => ['name' => 'Metformina', 'dose' => 5], 'expected_instance_revision' => 0];
        foreach ([1, 2] as $attempt) {
            $this->actingAs($this->investigator)->get($other)->assertOk();
            $this->actingAs($this->investigator)->post($url, $row)->assertRedirect($page."#tabela-{$form->id}-medications");
        }
        $this->assertSame(1, CrfRepeatingGroupRow::query()->count());
    }

    public function test_a_documented_gap_does_not_block_a_required_result_and_a_bad_stored_time_can_be_repaired(): void
    {
        $study = $this->studyWithMedications(dose: ['missing_codes' => ['unknown']], total: ['required' => true], rules: [
            ['id' => 'positive', 'path' => 'total_dose', 'message' => 'Suma musi być dodatnia.', 'assert' => ['field' => 'total_dose', 'operator' => 'gte', 'value' => 0]],
        ], moreFields: [['path' => 'taken_at', 'type' => 'datetime', 'label' => 'Przyjęto']]);
        $page = $this->enrol($study);
        $form = $this->form($page, 'V1');
        $this->actingAs($this->investigator)->post("/form-instances/{$form->id}/groups/medications/rows", [
            'data' => ['name' => 'Metformina', 'dose' => ['__missing' => ['code' => 'unknown']], 'taken_at' => '2026-12-01T10:00+01:00'], 'expected_instance_revision' => 0,
        ])->assertSessionHasNoErrors();
        $row = CrfRepeatingGroupRow::query()->sole();
        $errors = $form->fresh()->validation_errors;
        $this->assertArrayNotHasKey('total_dose', $errors);
        $this->assertArrayHasKey("medications.{$row->uuid}.taken_at", $errors);

        $this->actingAs($this->investigator)->put("/repeating-group-rows/{$row->id}", [
            'fields' => [['path' => 'name', 'value' => 'Metformina'], ['path' => 'dose', 'missing_code' => 'unknown'], ['path' => 'taken_at', 'value' => '2026-12-01T10:00']],
            'expected_row_revision' => 1, 'expected_instance_revision' => 1, 'reason' => 'Zapis czasu',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-01T10:00:00+01:00', $row->fresh()->data['taken_at']);
    }

    public function test_a_derived_field_of_an_older_form_is_still_typed_by_hand(): void
    {
        $study = $this->releasedStudy('pl', ['V1'], 'active', [['path' => 'bmi', 'type' => 'number', 'label' => 'BMI', 'source' => 'derived']], ['version' => 'clinic-crf.v2']);
        $page = $this->enrol($study);
        $form = $this->form($page, 'V1');
        $html = (string) $this->actingAs($this->investigator)->get($page)->assertDontSee('Program oblicza tę wartość')->getContent();
        $this->assertStringNotContainsString(' readonly', $html);
        $this->submitForm($this->investigator, $page, "#/form-instances/{$form->id}$#", ['fields[0][value]' => 'tak', 'fields[1][value]' => '24.5'])->assertSessionHasNoErrors();
        $this->assertSame(24.5, $form->fresh()->data['bmi']);
    }

    public function test_a_copy_of_one_participant_holds_their_rows_and_nobody_elses(): void
    {
        $study = $this->studyWithMedications();
        $pages = [$this->enrol($study), $this->enrol($study)];
        foreach ($pages as $index => $page) {
            $this->submitForm($this->investigator, $page, self::ADD, ['fields[0][value]' => "Lek {$index}", 'fields[1][value]' => '1'])->assertSessionHasNoErrors();
        }
        $subject = CrfRepeatingGroupRow::query()->orderBy('id')->firstOrFail()->formInstance->visit->subject;
        $builder = app(ClinicalExportSnapshotBuilder::class);
        $count = function (?int $subjectId) use ($builder, $study): array {
            $data = $builder->build($this->export($study, $subjectId))['clinical_data'];
            $datasets = $data[$subjectId === null ? 'regulated_reconstruction' : 'regulated_evidence_index']['datasets'];

            return array_map(fn (string $table): int => count($datasets["common.{$table}"]['records']), ['crf_repeating_group_rows', 'crf_rule_executions', 'crf_form_instances']);
        };
        [$rows, $rules, $forms] = $count(null);
        $this->assertSame([2, 2], [$rows, $forms]);
        $this->assertSame([1, intdiv($rules, 2), 1], $count($subject->id));
    }

    public function test_the_example_in_the_manual_is_a_valid_definition(): void
    {
        $this->assertSame(1, preg_match('/```json\n(.+?)\n```/s', (string) file_get_contents(base_path('docs/wiki/Formularze-eCRF-i-wersje.md')), $match));
        $schema = app(CrfSchemaValidator::class)->validateDefinition(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('medications', $schema['groups'][0]['path']);
    }

    /**
     * @param  array<string, mixed>  $limits
     * @param  list<string>  $visits
     * @param  array<string, mixed>  $dose
     * @param  list<array<string, mixed>>  $moreFields
     * @param  array<string, mixed>  $total
     * @param  list<array<string, mixed>>  $rules
     */
    private function studyWithMedications(array $limits = ['max_rows' => 5], array $visits = ['V1'], array $dose = [], array $moreFields = [], array $total = [], array $rules = []): Study
    {
        return $this->releasedStudy('pl', $visits, 'active', [
            ['path' => 'total_dose', 'type' => 'number', 'label' => 'Suma dawek', 'source' => 'derived', ...$total],
        ], [
            'version' => 'clinic-crf.v3',
            'rules' => $rules,
            'groups' => [[
                'path' => 'medications', 'label' => 'Leki towarzyszące', 'min_rows' => 1, ...$limits,
                'fields' => [
                    ['path' => 'name', 'type' => 'string', 'label' => 'Nazwa leku', 'required' => true],
                    ['path' => 'dose', 'type' => 'number', 'label' => 'Dawka', 'required' => true, 'unit' => 'mg', 'min' => 0, ...$dose],
                    ['path' => 'started', 'type' => 'partial_date', 'label' => 'Początek', 'missing_codes' => ['unknown']],
                    ['path' => 'ongoing', 'type' => 'boolean', 'label' => 'Nadal przyjmuje'],
                    ...$moreFields,
                ],
            ]],
            'calculations' => [['id' => 'sum', 'target' => 'total_dose', 'expression' => ['group' => 'medications', 'aggregate' => 'sum', 'field' => 'dose']]],
        ]);
    }

    private function export(Study $study, ?int $subjectId = null): ClinicalExport
    {
        return new ClinicalExport([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $study->tenant_id, 'study_id' => $study->id,
            'subject_id' => $subjectId, 'export_type' => $subjectId === null ? 'study_export' : 'subject_certified_copy',
        ]);
    }

    private function assertExportsKeepRows(Study $study, CrfRepeatingGroupRow $first, CrfRepeatingGroupRow $second, CrfRepeatingGroupRow $deleted): void
    {
        $builder = app(ClinicalExportSnapshotBuilder::class);
        $snapshot = $builder->build($this->export($study));
        $data = $snapshot['clinical_data'];

        $odm = simplexml_load_string(app(CdiscOdmExportService::class)->toXml($data));
        $odm->registerXPathNamespace('odm', 'http://www.cdisc.org/ns/odm/v1.3');
        $group = 'IG.FORM.BASELINE.V1.G.medications';
        $item = 'IT.BASELINE.V1.G.medications.';
        $this->assertCount(1, $odm->xpath("//odm:FormDef/odm:ItemGroupRef[@ItemGroupOID='{$group}' and @Mandatory='Yes']"));
        $this->assertCount(4, $odm->xpath("//odm:ItemGroupDef[@OID='{$group}' and @Repeating='Yes']/odm:ItemRef"));
        $this->assertCount(1, $odm->xpath("//odm:ItemDef[@OID='{$item}dose' and @DataType='float']"));
        $this->assertCount(2, $odm->xpath("//odm:ItemGroupData[@ItemGroupOID='{$group}']"));
        $this->assertCount(1, $odm->xpath("//odm:ItemGroupData[@ItemGroupOID='{$group}' and @ItemGroupRepeatKey='2']/odm:ItemData[@ItemOID='{$item}name' and @Value='Ramipryl']"));

        $csv = $builder->toCsv($data);
        $this->assertStringContainsString("groups.medications.{$first->uuid}.name", $csv);
        $this->assertStringContainsString("groups.medications.{$second->uuid}.dose", $csv);
        $this->assertStringNotContainsString($deleted->uuid, $csv);

        $html = $builder->toHtml($data, $snapshot['counts']);
        $this->assertStringContainsString('<td>Metformina</td><td>500.5</td><td>2024-03</td><td>Nie</td>', $html);
        $this->assertStringContainsString('Lek wpisany omyłkowo', $html);
        $this->assertStringContainsString('powód: Lek innego uczestnika', $html);
        $this->assertSame(FormStatus::Locked->value, $data['subjects'][0]['visits'][0]['forms'][0]['status']);
    }
}
