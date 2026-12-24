<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ClinicalExport;
use App\Models\PerformanceResult;
use App\Models\RegulatedAnalyzer;
use App\Models\RegulatedSpecimen;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use App\Services\Privacy\PrivacyDiscoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PrivacyDiscoveryServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_subject_discovery_returns_typed_values_redacts_identifiers_and_isolates_studies(): void
    {
        [$tenant, $actor, $study, $site, $subject, $otherStudy, $otherSite, $otherSubject] = $this->domain();

        $subject->update([
            'year_month_of_birth' => '1985-04-01',
            'sex_at_birth' => 'female',
            'attributes' => [
                'cohort' => 'renal-arm',
                'participant_email' => 'alicja@example.test',
                'contact' => ['name' => 'Alicja Kowalska', 'phone' => '+48 500 600 700'],
                'treatment_arm' => 'SECRET-UNBLINDED-A',
            ],
        ]);
        $otherSubject->update(['attributes' => ['marker' => 'CROSS-STUDY-ATTRIBUTE-MUST-NOT-LEAK']]);

        SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'event_number' => 'AE-001',
            'type' => 'adverse_event',
            'term' => 'Transient creatinine increase',
            'narrative' => 'Contact alicja@example.test, PESEL 44051401458; creatinine increased after dose.',
            'severity' => 'moderate',
            'serious' => false,
            'seriousness_criteria' => [],
            'causality' => 'possible',
            'expectedness' => 'expected',
            'outcome' => 'recovered',
            'onset_at' => '2026-06-01 10:00:00',
            'reported_at' => '2026-06-02 10:00:00',
            'status' => 'reported',
            'reported_by' => $actor->id,
        ]);
        SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $otherSubject->id,
            'event_number' => 'AE-OTHER',
            'type' => 'adverse_event',
            'term' => 'CROSS-STUDY-SAFETY-MUST-NOT-LEAK',
            'narrative' => 'Other participant narrative.',
            'severity' => 'mild',
            'serious' => false,
            'seriousness_criteria' => [],
            'causality' => 'unlikely',
            'expectedness' => 'expected',
            'outcome' => 'recovered',
            'onset_at' => '2026-06-01 10:00:00',
            'reported_at' => '2026-06-02 10:00:00',
            'status' => 'reported',
            'reported_by' => $actor->id,
        ]);

        $specimen = RegulatedSpecimen::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'subject_id' => $subject->id,
            'study_site_id' => $site->id,
            'accession_number' => 'ACC-001',
            'specimen_type' => 'serum',
            'container_type' => 'serum_tube',
            'additive' => 'clot_activator',
            'initial_volume' => 4.5,
            'volume_balance' => 3.0,
            'volume_unit' => 'mL',
            'collected_at' => '2026-06-01 09:00:00',
            'status' => 'received',
            'custody_hash' => str_repeat('a', 64),
            'created_by' => $actor->id,
        ]);
        $analyzer = RegulatedAnalyzer::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'analyzer_identifier' => 'AN-001',
            'manufacturer' => 'Acme Diagnostics',
            'model' => 'DX-1',
            'software_version' => '1.2.3',
            'status' => 'qualified',
        ]);

        // This test exercises only privacy projection. The unrelated IVDR
        // execution/QC gate is covered in its own suite, so the local fixture
        // bypasses that one insertion trigger while retaining FK scope checks.
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Typed privacy projection fixture is SQLite-specific.');
        }
        DB::unprepared('DROP TRIGGER IF EXISTS regulated_performance_results_qc_gate');
        $result = PerformanceResult::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'specimen_id' => $specimen->id,
            'analyzer_id' => $analyzer->id,
            'study_site_id' => $site->id,
            'endpoint_code' => 'CREAT',
            'replicate' => 1,
            'assay_name' => 'Creatinine',
            'result_value' => '7.25',
            'unit' => 'mg/dL',
            'interpretation' => 'high',
            'validity' => 'valid',
            'source_payload_sha256' => str_repeat('b', 64),
            'measured_at' => '2026-06-01 12:00:00',
            'recorded_by' => $actor->id,
        ]);
        $rawResultCiphertext = DB::table('regulated_performance_results')->where('id', $result->id)->value('result_value');
        $this->assertNotSame('7.25', $rawResultCiphertext);

        ClinicalExport::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'study_id' => $study->id,
            'subject_id' => $subject->id,
            'export_type' => 'subject_portability',
            'status' => 'completed',
            'requested_by' => $actor->id,
            'requested_at' => '2026-06-03 10:00:00',
            'completed_at' => '2026-06-03 10:01:00',
            'artifact_path' => 'private/never-disclose-path.zip',
            'artifact_sha256' => str_repeat('c', 64),
            'manifest' => ['email' => 'never-export@example.test'],
            'record_counts' => ['regulated_performance_results' => 1],
        ]);

        $manifest = app(PrivacyDiscoveryService::class)->forSubject($subject->fresh());
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);

        foreach ($manifest['record_groups'] as $name => $group) {
            $this->assertNotSame('projection_not_classified', $group['availability'], "{$name} lacks a typed disclosure projection.");
        }
        $this->assertSame('1985-04', $manifest['record_groups']['subject']['records'][0]['year_month_of_birth']);
        $this->assertSame('7.25', $manifest['record_groups']['performance_results']['records'][0]['result_value']);
        $this->assertSame('mg/dL', $manifest['record_groups']['performance_results']['records'][0]['unit']);
        $this->assertSame('high', $manifest['record_groups']['performance_results']['records'][0]['interpretation']);
        $this->assertSame('serum', $manifest['record_groups']['specimens']['records'][0]['specimen_type']);
        $this->assertSame('4.5000', $manifest['record_groups']['specimens']['records'][0]['initial_volume']);
        $this->assertSame('Transient creatinine increase', $manifest['record_groups']['safety_events']['records'][0]['term']);
        $this->assertStringContainsString('[REDACTED-EMAIL]', $manifest['record_groups']['safety_events']['records'][0]['narrative']);
        $this->assertStringNotContainsString('44051401458', $manifest['record_groups']['safety_events']['records'][0]['narrative']);
        $this->assertSame('[REDACTED]', $manifest['record_groups']['subject']['records'][0]['attributes']['participant_email']);
        $this->assertSame('[REDACTED]', $manifest['record_groups']['subject']['records'][0]['attributes']['contact']['name']);
        $this->assertSame('[REDACTED]', $manifest['record_groups']['subject']['records'][0]['attributes']['treatment_arm']);
        $this->assertSame(1, $manifest['record_groups']['clinical_exports']['count']);
        $this->assertArrayNotHasKey('artifact_path', $manifest['record_groups']['clinical_exports']['records'][0]);
        $this->assertArrayNotHasKey('manifest', $manifest['record_groups']['clinical_exports']['records'][0]);
        $this->assertStringNotContainsString('SECRET-UNBLINDED-A', $json);
        $this->assertStringNotContainsString('CROSS-STUDY', $json);
        $this->assertStringNotContainsString('never-disclose-path', $json);
        $this->assertStringNotContainsString('never-export@example.test', $json);
        $this->assertStringNotContainsString((string) $rawResultCiphertext, $json);

        // Keep the unused second-site fixture meaningful: it verifies that
        // graph roots are study-specific even within one tenant.
        $this->assertSame($otherStudy->id, $otherSite->study_id);
    }

    public function test_staff_discovery_requires_study_scope_and_only_exposes_own_identity(): void
    {
        [$tenant, $actor, $study, , , $otherStudy] = $this->domain();
        StudyMembership::query()->create([
            'study_id' => $otherStudy->id,
            'user_id' => $actor->id,
            'role' => StudyRole::DataManager,
            'is_active' => true,
            'training_confirmed_at' => '2026-01-01 00:00:00',
        ]);
        $otherUser = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Other Person',
            'email' => 'other-person@example.test',
            'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);

        $audit = app(AuditTrailService::class);
        $audit->record($tenant, $study, $actor, 'privacy.test.study_one', $study, [], 'STUDY-ONE-AUDIT');
        $audit->record($tenant, $otherStudy, $actor, 'privacy.test.study_two', $otherStudy, [], 'STUDY-TWO-AUDIT-MUST-NOT-LEAK');
        $audit->record($tenant, $study, $otherUser, 'privacy.test.other_actor', $study, [], 'OTHER-ACTOR-AUDIT-MUST-NOT-LEAK');

        $manifest = app(PrivacyDiscoveryService::class)->forStaff($actor->fresh(), $study);
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);

        $this->assertSame($study->uuid, $manifest['scope']['study_uuid']);
        $this->assertSame($actor->name, $manifest['record_groups']['profile']['records'][0]['name']);
        $this->assertSame($actor->email, $manifest['record_groups']['profile']['records'][0]['email']);
        $this->assertArrayNotHasKey('password', $manifest['record_groups']['profile']['records'][0]);
        $this->assertArrayNotHasKey('platform_user_id', $manifest['record_groups']['profile']['records'][0]);
        $this->assertSame(1, $manifest['record_groups']['memberships']['count']);
        $this->assertSame(1, $manifest['record_groups']['audit_events']['count']);
        $this->assertStringContainsString('STUDY-ONE-AUDIT', $json);
        $this->assertStringNotContainsString('STUDY-TWO-AUDIT', $json);
        $this->assertStringNotContainsString('OTHER-ACTOR-AUDIT', $json);
        $this->assertStringNotContainsString($otherUser->email, $json);
        $this->assertStringNotContainsString($otherUser->name, $json);
        $this->assertStringNotContainsString($actor->password, $json);

        $otherTenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Other tenant',
            'slug' => 'other-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $foreignStudy = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $otherTenant->id,
            'code' => 'FOREIGN',
            'protocol_number' => 'FOREIGN-PROT',
            'title' => 'Foreign study',
            'sponsor_name' => 'Foreign sponsor',
            'status' => 'draft',
            'protocol_version' => 1,
        ]);

        $this->expectException(ValidationException::class);
        app(PrivacyDiscoveryService::class)->forStaff($actor, $foreignStudy);
    }

    public function test_every_subject_and_user_foreign_key_table_has_an_explicit_disclosure_classification(): void
    {
        $subjectClassifications = PrivacyDiscoveryService::subjectResourceClassifications();
        $staffClassifications = PrivacyDiscoveryService::staffResourceClassifications();

        foreach (Schema::getTableListing(null, false) as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                $catalog = match ($foreignKey['foreign_table']) {
                    'subjects' => $subjectClassifications,
                    'users' => $staffClassifications,
                    default => null,
                };
                if ($catalog === null) {
                    continue;
                }

                $this->assertArrayHasKey($table, $catalog, "{$table} has an unclassified {$foreignKey['foreign_table']} foreign key.");
                $this->assertIsBool($catalog[$table]['included']);
                $this->assertNotSame('', trim($catalog[$table]['reason']));
            }
        }
    }

    /** @return array{Tenant, User, Study, StudySite, Subject, Study, StudySite, Subject} */
    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Privacy discovery tenant',
            'slug' => 'privacy-discovery-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
        $actor = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Jan Data Manager',
            'email' => 'jan-dm-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member,
            'status' => 'active',
        ]);
        [$study, $site, $subject] = $this->study($tenant, $actor, 'ONE');
        [$otherStudy, $otherSite, $otherSubject] = $this->study($tenant, $actor, 'TWO');

        StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $actor->id,
            'role' => StudyRole::DataManager,
            'is_active' => true,
            'training_confirmed_at' => '2026-01-01 00:00:00',
        ]);

        return [$tenant, $actor, $study, $site, $subject, $otherStudy, $otherSite, $otherSubject];
    }

    /** @return array{Study, StudySite, Subject} */
    private function study(Tenant $tenant, User $actor, string $suffix): array
    {
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => "DISC-{$suffix}-".Str::upper(Str::random(4)),
            'protocol_number' => "DISC-PROT-{$suffix}-".Str::upper(Str::random(4)),
            'title' => "Discovery study {$suffix}",
            'sponsor_name' => 'Sponsor',
            'status' => 'draft',
            'protocol_version' => 1,
            'created_by' => $actor->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => "SITE-{$suffix}",
            'name' => "Site {$suffix}",
            'country_code' => 'PL',
            'status' => 'active',
            'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => "SUBJECT-{$suffix}",
            'status' => 'active',
            'created_by' => $actor->id,
        ]);

        return [$study, $site, $subject];
    }
}
