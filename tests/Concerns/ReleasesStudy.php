<?php

namespace Tests\Concerns;

use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** A study configured and released by four people, ready for its first participant. */
trait ReleasesStudy
{
    protected User $admin;

    protected User $manager;

    protected User $investigator;

    protected User $monitor;

    /** @param array<string, mixed> $values */
    protected function register(Study $study, array $values = []): string
    {
        $this->submitForm($this->investigator, "/studies/{$study->id}", '#/subjects$#', [
            'study_site_id' => $study->sites()->sole()->id, ...$values,
        ])->assertSessionHasNoErrors();

        return '/subjects/'.Subject::query()->latest('id')->firstOrFail()->id;
    }

    /**
     * @param  list<string>  $visits
     * @param  list<array<string, mixed>>  $extraFields
     * @param  array<string, mixed>  $definition  other parts of the form, for example tables
     */
    protected function releasedStudy(string $language = 'pl', array $visits = ['V1'], string $phase = 'recruiting', array $extraFields = [], array $definition = []): Study
    {
        $tenant = Tenant::factory()->create();
        foreach (['admin' => 'tenant_admin', 'manager' => 'member', 'investigator' => 'member', 'monitor' => 'member'] as $name => $role) {
            $this->{$name} = User::factory()->for($tenant)->create(['tenant_role' => $role, 'status' => 'active', 'password' => Hash::make('secret-pass')]);
        }
        $send = fn (User $actor, string $url, array $data = [], string $method = 'post') => $this->actingAs($actor)->{$method}($url, $data)->assertSessionHasNoErrors()->assertRedirect();

        $send($this->admin, '/studies', ['code' => 'DEMO-1', 'protocol_number' => 'P-1', 'title' => 'Badanie', 'sponsor_name' => 'Sponsor syntetyczny']);
        $study = Study::query()->sole();
        $url = "/studies/{$study->id}";
        $send($this->admin, "{$url}/sites", ['code' => 'PL01', 'name' => 'Ośrodek testowy', 'country_code' => 'PL', 'timezone' => 'Europe/Warsaw']);
        foreach ([[$this->manager, 'data_manager'], [$this->investigator, 'investigator'], [$this->monitor, 'monitor']] as [$user, $role]) {
            $send($this->admin, "{$url}/memberships", ['user_id' => $user->id, 'role' => $role, 'training_confirmed' => 1]);
        }
        $study->memberships()->where('user_id', $this->admin->id)->sole()->update(['training_confirmed_at' => now()]);

        $send($this->admin, "{$url}/forms", ['code' => 'BASELINE', 'name' => 'Wizyta bazowa', 'version' => 1, 'schema_definition' => json_encode([
            'version' => 'clinic-crf.v1',
            'fields' => [['path' => 'visit.performed', 'type' => 'choice', 'label' => 'Czy wizyta się odbyła', 'required' => true, 'options' => ['tak', 'nie']], ...$extraFields],
            ...$definition,
        ])]);
        $form = $study->forms()->sole();
        $send($this->manager, "/forms/{$form->id}/publish");
        $send($this->admin, "{$url}/consent-documents", [
            'consent_type' => 'main_icf', 'version' => '1.0', 'title' => 'Zgoda główna', 'document_sha256' => str_repeat('a', 64), 'language_code' => $language,
        ]);
        $send($this->manager, '/consent-documents/'.$study->consentDocuments()->sole()->id.'/approve');
        foreach ($visits as $index => $code) {
            $send($this->admin, "{$url}/visit-templates", [
                'code' => $code, 'name' => $index === 0 ? 'Wizyta bazowa' : "Wizyta {$code}", 'sequence' => $index + 1, 'day_offset' => $index * 14,
                'window_before_days' => 0, 'window_after_days' => 3, 'form_ids' => [$form->id],
            ]);
        }
        $send($this->admin, "/clinical-extensions{$url}/study-builds");
        $build = StudyBuildRelease::query()->sole();
        $send($this->manager, "/clinical-extensions/study-builds/{$build->id}/approve", ['password' => 'secret-pass']);
        $send($this->admin, "{$url}/release", ['target_status' => $phase, 'checklist' => array_fill_keys([
            'protocol_approved', 'ethics_regulatory_ready', 'metadata_approved', 'access_and_training_ready', 'privacy_and_security_ready',
        ], 1)]);
        $send($this->admin, '/sites/'.$study->sites()->sole()->id.'/activate', ['principal_investigator_id' => $this->investigator->id, 'checklist' => array_fill_keys([
            'local_approval_ready', 'contract_and_budget_ready', 'delegation_log_ready', 'staff_training_ready', 'facilities_ready',
        ], 1)]);

        return $study->fresh();
    }
}
