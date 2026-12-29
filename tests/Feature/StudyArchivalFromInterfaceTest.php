<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Models\ArchiveCheckpoint;
use App\Models\ClinicalExport;
use App\Models\Study;
use App\Models\StudyCloseoutSnapshot;
use App\Models\User;
use App\Services\Clinical\StudyCloseoutService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\AssertsAccessibleMarkup;
use Tests\Concerns\CompletesParticipants;
use Tests\Concerns\ReleasesStudy;
use Tests\Concerns\SubmitsRenderedForms;
use Tests\TestCase;

class StudyArchivalFromInterfaceTest extends TestCase
{
    use AssertsAccessibleMarkup;
    use CompletesParticipants;
    use RefreshDatabase;
    use ReleasesStudy;
    use SubmitsRenderedForms;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clinic.release.require_active_study_build' => true]);
        Storage::fake('local');
        // The database compares dates with its own clock, so the story has to end before now.
        $this->travel(-3)->hours();
    }

    public function test_the_export_follows_the_summary_the_study_was_closed_with(): void
    {
        $study = $this->closedStudy(summaries: 2);
        [$first, $second] = StudyCloseoutSnapshot::query()->with('approval')->orderBy('attempt')->get()->all();
        $this->assertNotNull($first->approval);
        $this->assertTrue($second->is(app(StudyCloseoutService::class)->assertApprovedForClose($study)));

        $this->submitForm($this->manager, "/studies/{$study->id}/data-management", '#/exports$#')->assertSessionHasNoErrors();
        $export = ClinicalExport::query()->sole();
        $this->assertSame('completed', $export->status);
        $this->assertSame($second->uuid, data_get($export->manifest, 'archive_lifecycle.closeout_snapshot_uuid'));
    }

    public function test_two_people_archive_a_closed_study_from_the_screen(): void
    {
        $signer = $this->useArchive();
        $study = $this->closedStudy(summaries: 2);
        $page = "/studies/{$study->id}/retention";
        $secret = ['password' => 'secret-pass'];

        $this->actingAs($this->manager)->get("/studies/{$study->id}/closeout")->assertSee($page);
        $this->assertNextStep($this->manager, $page, 'ustal okres przechowywania');
        $this->submitForm($this->manager, $page, '#/retention-policies$#', ['retention_years' => '25'])->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($this->manager, $page, '#/retention-policies/\d+/approve$#'), 'Autor nie zatwierdza własnego okresu.');
        $this->submitForm($this->admin, $page, '#/retention-policies/\d+/approve$#', $secret)->assertSessionHasNoErrors();

        $this->assertNextStep($this->manager, $page, 'utwórz eksport');
        $this->submitForm($this->manager, $page, '#/exports$#')->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertNextStep($this->manager, $page, 'zapisz eksport w archiwum');
        $this->submitForm($this->manager, $page, '#/archive-checkpoints$#')->assertRedirect($page)->assertSessionHasNoErrors();
        $checkpoint = ArchiveCheckpoint::query()->sole();

        $this->assertNextStep($this->admin, $page, 'potwierdź, że kopii nie można zmienić');
        $this->assertFalse($this->hasForm($this->manager, $page, '#/worm-evidence$#'), 'Kopię potwierdza druga osoba.');
        $this->actingAs($this->admin)->get($page)->assertSee($checkpoint->object_key)->assertSee($checkpoint->artifact_sha256);
        $entered = ['object_version_id' => 'wersja-1', 'provider_receipt_id' => 'ARCH/1'];
        $fixed = ['worm_provider' => 'archiwum-testowe', 'object_lock_mode' => 'COMPLIANCE', 'retention_until' => $checkpoint->retention_until->format('Y-m-d')];
        $document = $this->actingAs($this->admin)->post("/archive-checkpoints/{$checkpoint->id}/receipt-document", $entered + $fixed)
            ->assertOk()->assertDownload("potwierdzenie-archiwum-{$checkpoint->uuid}.json")->getContent();
        $signature = $signer($document);

        // Changed after signing: refused, and what was typed stays on the screen.
        $this->submitForm($this->admin, $page, '#/worm-evidence$#', ['object_version_id' => 'wersja-2', 'provider_signature' => $signature] + $entered + $secret)
            ->assertRedirect($page)->assertSessionHasErrors(['provider_signature' => 'Podpis nie pasuje. Podpisz plik pobrany po wpisaniu tych samych danych, bez żadnych zmian w jego treści, kluczem archiwum tej instalacji.']);
        $this->actingAs($this->admin)->get($page)->assertSee('value="wersja-2"', false);
        $this->submitForm($this->admin, $page, '#/worm-evidence$#', $entered + ['provider_signature' => chunk_split($signature, 64)] + $secret)->assertSessionHasNoErrors();
        $this->assertSame('worm_evidence_recorded', $checkpoint->fresh()->status);

        $this->travel(2)->minutes();
        $this->assertNextStep($this->manager, $page, 'przygotuj wniosek o archiwizację');
        $this->submitForm($this->manager, $page, '#/archive-requests$#', ['reason' => 'Badanie zakończone, kopia potwierdzona'] + $secret)->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($this->manager, $page, '#/study-archive-requests/\d+/approve$#'), 'Wniosek zatwierdza druga osoba.');
        $this->assertNextStep($this->admin, $page, 'zatwierdź archiwizację');
        $this->submitForm($this->admin, $page, '#/study-archive-requests/\d+/approve$#', ['attestation' => 'Sprawdzono eksport i potwierdzenie archiwum'] + $secret)->assertRedirect($page)->assertSessionHasNoErrors();

        $this->assertSame(StudyStatus::Archived, $study->fresh()->status);
        $screen = $this->actingAs($this->monitor)->get($page)->assertSee('Badanie jest zarchiwizowane')->assertSee($checkpoint->artifact_sha256);
        $this->assertAccessiblePage($screen->getContent());
        $this->actingAs($this->admin)->get("/studies/{$study->id}/closeout")->assertSee('Zobacz kopię w archiwum');
    }

    public function test_a_wrong_request_is_rejected_and_the_study_is_archived_with_a_new_one(): void
    {
        $signer = $this->useArchive();
        $study = $this->closedStudy();
        $page = "/studies/{$study->id}/retention";
        $secret = ['password' => 'secret-pass'];
        $reject = '#/study-archive-requests/\d+/reject$#';
        $this->submitForm($this->manager, $page, '#/retention-policies$#')->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/retention-policies/\d+/approve$#', $secret)->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/exports$#')->assertSessionHasNoErrors();
        $firstCopy = $this->confirmedCopy($page, $signer);

        $this->submitForm($this->manager, $page, '#/archive-requests$#', ['reason' => 'Wniosek z błędnym uzasadnieniem'] + $secret)->assertSessionHasNoErrors();
        $this->assertFalse($this->hasForm($this->manager, $page, $reject), 'Wniosek odrzuca druga osoba.');
        $this->submitForm($this->admin, $page, $reject, ['reason' => 'Podano nieprawdziwy powód', 'password' => 'inne-haslo'])
            ->assertRedirect($page)->assertSessionHasErrors('password');
        $this->actingAs($this->admin)->get($page)->assertSee('value="Podano nieprawdziwy powód"', false);
        $this->submitForm($this->admin, $page, $reject, ['reason' => 'Podano nieprawdziwy powód'] + $secret)
            ->assertRedirect($page)->assertSessionHasNoErrors()->assertSessionHas('status', 'Wniosek o archiwizację odrzucono. Możesz przygotować nowy.');

        // The confirmed copy still counts, so only the request has to be prepared again.
        $this->travel(2)->minutes();
        $this->assertNextStep($this->manager, $page, 'przygotuj wniosek o archiwizację');
        $this->actingAs($this->manager)->get($page)->assertSee('Wniosek o archiwizację został odrzucony')
            ->assertSee('Podano nieprawdziwy powód')->assertSee(substr($firstCopy->artifact_sha256, 0, 16));
        $this->submitForm($this->manager, $page, '#/archive-requests$#', ['reason' => 'Wniosek ze złym eksportem'] + $secret)->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get($page)->assertDontSee('Wniosek o archiwizację został odrzucony')->assertSee('Odrzucone wnioski (1)');
        $this->submitForm($this->admin, $page, $reject, ['reason' => 'Eksport trzeba przygotować od nowa'] + $secret)->assertSessionHasNoErrors();

        // A new export replaces the rejected one and goes through every step again.
        $this->travel(2)->minutes();
        $this->submitForm($this->manager, $page, '#/exports$#')->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertNextStep($this->manager, $page, 'zapisz eksport w archiwum');
        $secondCopy = $this->confirmedCopy($page, $signer);
        $this->assertFalse($secondCopy->is($firstCopy));
        $this->assertNextStep($this->manager, $page, 'przygotuj wniosek o archiwizację');
        $this->submitForm($this->manager, $page, '#/archive-requests$#', ['reason' => 'Badanie zakończone, kopia potwierdzona'] + $secret)->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/study-archive-requests/\d+/approve$#', ['attestation' => 'Sprawdzono eksport i potwierdzenie archiwum'] + $secret)->assertSessionHasNoErrors();

        $study->refresh();
        $this->assertSame(StudyStatus::Archived, $study->status);
        $this->assertSame($secondCopy->id, $study->archiveRequest->archive_checkpoint_id);
        $screen = $this->actingAs($this->monitor)->get($page)->assertSee('Badanie jest zarchiwizowane')
            ->assertSee('Odrzucone wnioski (2)')->assertSee('Podano nieprawdziwy powód')->assertSee('Eksport trzeba przygotować od nowa');
        $this->assertAccessiblePage($screen->getContent());
    }

    public function test_a_copy_made_before_the_closure_is_not_mistaken_for_the_archive(): void
    {
        [$study] = $this->studyReadyForSummary();
        $page = "/studies/{$study->id}/retention";
        $this->submitForm($this->manager, $page, '#/retention-policies$#')->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/retention-policies/\d+/approve$#', ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, "/studies/{$study->id}/data-management", '#/exports$#')->assertSessionHasNoErrors();
        $this->assertNextStep($this->manager, $page, 'zamknij badanie');
        $this->submitForm($this->manager, $page, '#/archive-checkpoints$#')->assertSessionHasNoErrors();

        $this->travel(2)->minutes();
        $this->closeStudy($study);
        $this->assertNextStep($this->manager, $page, 'utwórz eksport');
        $this->actingAs($this->manager)->get($page)->assertSee('Ta kopia nie wystarczy do archiwizacji badania');
    }

    public function test_without_an_archive_the_screen_says_what_is_missing(): void
    {
        $study = $this->closedStudy();
        $page = "/studies/{$study->id}/retention";
        $this->submitForm($this->manager, $page, '#/retention-policies$#')->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/retention-policies/\d+/approve$#', ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/exports$#')->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/archive-checkpoints$#')->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($page)->assertSee('Archiwum nie jest jeszcze ustawione.')->assertSee('ECRF_ARCHIVE_RECEIPT_PUBLIC_KEY');
        $this->assertFalse($this->hasForm($this->admin, $page, '#/worm-evidence$#'));
        $this->actingAs($this->admin)->from($page)->post('/archive-checkpoints/'.ArchiveCheckpoint::query()->sole()->id.'/receipt-document', [
            'worm_provider' => 'archiwum-testowe', 'object_lock_mode' => 'COMPLIANCE', 'object_version_id' => 'wersja-1',
            'provider_receipt_id' => 'ARCH/1', 'retention_until' => now()->addYears(30)->format('Y-m-d'),
        ])->assertSessionHasErrors('worm_provider');
    }

    public function test_an_export_whose_file_is_gone_is_explained(): void
    {
        $study = $this->closedStudy();
        $page = "/studies/{$study->id}/retention";
        $this->submitForm($this->manager, $page, '#/retention-policies$#')->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/retention-policies/\d+/approve$#', ['password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/exports$#')->assertSessionHasNoErrors();
        Storage::disk('local')->delete(ClinicalExport::query()->sole()->artifact_path);

        $this->submitForm($this->manager, $page, '#/archive-checkpoints$#')->assertRedirect($page)->assertSessionHasErrors('export');
        $this->submitForm($this->manager, "/studies/{$study->id}/data-management", '#/exports$#')->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/archive-checkpoints$#')->assertSessionHasNoErrors();
        $this->assertSame(ClinicalExport::query()->latest('id')->first()->id, ArchiveCheckpoint::query()->sole()->clinical_export_id);
    }

    public function test_people_who_only_read_the_history_see_no_forms(): void
    {
        $study = $this->releasedStudy();
        $page = "/studies/{$study->id}/retention";
        $this->submitForm($this->manager, $page, '#/retention-policies$#')->assertSessionHasNoErrors();
        $this->submitForm($this->manager, $page, '#/legal-holds$#', ['reason' => 'Zapowiedziana kontrola urzędu'])->assertSessionHasNoErrors();

        $this->assertFalse($this->hasForm($this->monitor, $page, '#/(retention-policies|legal-holds|archive-checkpoints|exports)#'));
        $this->actingAs($this->monitor)->get($page)->assertSee('Zapowiedziana kontrola urzędu');
        $this->assertFalse($this->hasForm($this->manager, $page, '#/legal-holds/\d+/release$#'), 'Blokadę zwalnia druga osoba.');
        $this->submitForm($this->admin, $page, '#/legal-holds/\d+/release$#', ['reason' => 'Kontrola się zakończyła', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
    }

    public function test_a_finished_study_no_longer_accepts_configuration_changes(): void
    {
        $study = $this->closedStudy();
        $page = "/studies/{$study->id}";
        $form = $study->forms()->firstOrFail();
        $draft = $study->forms()->create(['uuid' => (string) Str::uuid(), 'code' => 'ROBOCZY', 'name' => 'Roboczy', 'version' => 1,
            'status' => 'draft', 'schema_definition' => $form->schema_definition, 'schema_sha256' => $form->schema_sha256, 'created_by' => $this->manager->id]);
        $definition = json_encode($form->schema_definition, JSON_THROW_ON_ERROR);
        $before = [$study->sites()->count(), $study->forms()->count()];

        foreach ([
            "{$page}/sites" => ['code' => 'PL09', 'name' => 'Nowy ośrodek', 'country_code' => 'PL', 'timezone' => 'Europe/Warsaw'],
            "{$page}/forms" => ['code' => 'NOWY', 'name' => 'Nowy', 'version' => 1, 'schema_definition' => $definition],
            "{$page}/forms/import" => ['package_file' => UploadedFile::fake()->createWithContent('formularz.json', $definition), 'code' => 'PLIK', 'name' => 'Z pliku', 'version' => 1],
            "/forms/{$draft->id}/publish" => [],
        ] as $url => $data) {
            $this->actingAs($this->admin)->from($page)->post($url, $data)->assertRedirect($page)->assertSessionHasErrors(['operational_state']);
        }
        $amendment = $study->protocolAmendments()->create(['uuid' => (string) Str::uuid(), 'title' => 'Poprawka 1', 'summary' => 'Rozpoczęta przed zamknięciem', 'sequence' => 1, 'risk_level' => 'low', 'status' => 'draft',
            'from_version' => $study->protocol_version, 'to_version' => $study->protocol_version + 1,
            'base_snapshot' => [], 'proposed_snapshot' => [], 'diff' => [], 'impact_analysis' => [], 'created_by' => $this->manager->id]);
        $this->actingAs($this->admin)->post("/protocol-amendments/{$amendment->id}/transition", ['target_status' => 'test', 'reason' => 'Próba po zamknięciu badania'])
            ->assertSessionHasErrors(['operational_state']);
        $this->assertSame('draft', $amendment->fresh()->status);
        $this->assertSame($before, [$study->sites()->count(), $study->forms()->count()]);
        $this->assertSame('draft', $draft->fresh()->status);

        $this->actingAs($this->admin)->get($page)->assertOk()
            ->assertSee('Badanie jest zamknięte.')->assertSee('Zobacz zamknięcie badania')
            ->assertDontSee('id="osrodki"', false)->assertDontSee('id="formularze"', false)
            ->assertDontSee(route('studies.forms.import', $study))->assertDontSee(route('forms.publish', $draft));
        $this->actingAs($this->admin)->get("{$page}/profile-a")->assertOk()->assertSee('nie można już zmienić')
            ->assertDontSee(route('profile-a.amendments.store', $study));
    }

    private function assertNextStep(User $actor, string $page, string $step): void
    {
        $screen = $this->actingAs($actor)->get($page)->assertOk()->assertSee('Następny krok: '.$step);
        $this->assertAccessiblePage($screen->getContent());
    }

    /** @return Closure(string): string signs a document the way the archive keeper does */
    private function useArchive(): Closure
    {
        $keys = sodium_crypto_sign_keypair();
        config([
            'clinic.archive.provider_id' => 'archiwum-testowe',
            'clinic.archive.receipt_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);

        return fn (string $document): string => base64_encode(sodium_crypto_sign_detached($document, sodium_crypto_sign_secretkey($keys)));
    }

    /** Copies the latest export to the archive and records its signed confirmation. */
    private function confirmedCopy(string $page, Closure $signer): ArchiveCheckpoint
    {
        $this->submitForm($this->manager, $page, '#/archive-checkpoints$#')->assertSessionHasNoErrors();
        $checkpoint = ArchiveCheckpoint::query()->latest('id')->firstOrFail();
        $entered = ['object_version_id' => 'wersja-1', 'provider_receipt_id' => "ARCH/{$checkpoint->id}"];
        $document = $this->actingAs($this->admin)->post("/archive-checkpoints/{$checkpoint->id}/receipt-document", $entered + [
            'worm_provider' => 'archiwum-testowe', 'object_lock_mode' => 'COMPLIANCE', 'retention_until' => $checkpoint->retention_until->format('Y-m-d'),
        ])->assertOk()->getContent();
        $this->submitForm($this->admin, $page, "#/archive-checkpoints/{$checkpoint->id}/worm-evidence$#", $entered + [
            'provider_signature' => $signer($document), 'password' => 'secret-pass',
        ])->assertSessionHasNoErrors();
        $this->travel(2)->minutes();

        return $checkpoint->fresh();
    }

    /** A closed study; with two summaries, a form was corrected after the first one had been approved. */
    private function closedStudy(int $summaries = 1): Study
    {
        [$study, $participant] = $this->studyReadyForSummary();
        if ($summaries === 2) {
            $this->travel(2)->minutes(); // signatures are limited per minute
            $this->summarise($study);
            $form = $this->form($participant, 'V1');
            $this->submitForm($this->manager, $participant, "#/form-instances/{$form->id}/unlock-requests$#", ['reason' => 'Ponowna kontrola wartości'])->assertSessionHasNoErrors();
            $this->submitForm($this->admin, $participant, '#/unlock-requests/\d+/approve$#', ['password' => 'secret-pass', 'reason' => 'Kontrola uzasadniona źródłem'])->assertSessionHasNoErrors();
            $this->submitForm($this->investigator, $participant, "#/form-instances/{$form->id}$#", ['fields[0][value]' => 'nie', 'reason' => 'Pomyłka przy wpisie'])->assertSessionHasNoErrors();
            $this->submitForm($this->investigator, $participant, "#/form-instances/{$form->id}/complete$#")->assertSessionHasNoErrors();
            $this->signAndLock($participant, $form);
        }
        $this->travel(2)->minutes();

        return $this->closeStudy($study);
    }

    private function summarise(Study $study): void
    {
        $page = "/studies/{$study->id}/closeout";
        $this->submitForm($this->manager, $page, '#/closeout-snapshots$#', ['reason' => 'Zakończono zbieranie i kontrolę danych', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/approve$#', ['attestation' => 'Sprawdzono stan i wyjaśnienia braków', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
    }

    private function closeStudy(Study $study): Study
    {
        $page = "/studies/{$study->id}/closeout";
        $this->summarise($study);
        $this->submitForm($this->manager, $page, '#/database-lock$#', ['reason' => 'Dane są kompletne i sprawdzone', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->submitForm($this->admin, $page, '#/studies/\d+/close$#', ['reason' => 'Badanie zakończone zgodnie z protokołem', 'password' => 'secret-pass'])->assertSessionHasNoErrors();
        $this->travel(2)->minutes();

        return $study->fresh();
    }
}
