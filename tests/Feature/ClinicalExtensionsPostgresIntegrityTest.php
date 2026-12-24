<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ClinicalIntegration;
use App\Models\ParticipantEvidenceEnvelope;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClinicalExtensionsPostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL trigger integrity test.');
        }
    }

    public function test_extension_lifecycle_triggers_are_installed(): void
    {
        $names = DB::table('pg_trigger')
            ->whereIn('tgname', [
                'study_build_releases_protected',
                'terminology_releases_protected',
                'medical_coding_assignments_protected',
                'participant_evidence_protected',
            ])
            ->where('tgenabled', '<>', 'D')
            ->pluck('tgname')
            ->all();

        $this->assertEqualsCanonicalizing([
            'study_build_releases_protected',
            'terminology_releases_protected',
            'medical_coding_assignments_protected',
            'participant_evidence_protected',
        ], $names);
    }

    public function test_raw_sql_cannot_mutate_study_build(): void
    {
        [$study, , , $user] = $this->fixture();
        $build = StudyBuildRelease::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'version' => 1,
            'protocol_version' => 1, 'status' => 'draft',
            'manifest' => ['contract' => 'clinic-study-build.v1'],
            'manifest_sha256' => hash('sha256', CanonicalJson::encode(['contract' => 'clinic-study-build.v1'])),
            'generated_by' => $user->id,
        ]);
        try {
            DB::table('study_build_releases')->where('id', $build->id)
                ->update(['manifest_sha256' => str_repeat('f', 64)]);
            $this->fail('Expected PostgreSQL study-build trigger rejection.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_raw_sql_cannot_delete_participant_evidence(): void
    {
        [$study, $site, $subject, , $integration] = $this->fixture();
        $envelope = ParticipantEvidenceEnvelope::query()->create([
            'uuid' => (string) Str::uuid(), 'clinical_integration_id' => $integration->id,
            'study_id' => $study->id, 'study_site_id' => $site->id, 'subject_id' => $subject->id,
            'evidence_type' => 'epro', 'contract_version' => 'clinic-participant-evidence.v1',
            'external_message_id' => 'PG-EVIDENCE-001', 'nonce' => 'nonce_'.Str::random(24),
            'observed_at' => now(), 'received_at' => now(), 'offline_captured' => false,
            'timezone_offset_minutes' => 120, 'payload' => ['values' => ['score' => 1]],
            'payload_sha256' => hash('sha256', 'payload'), 'canonical_sha256' => hash('sha256', 'canonical'),
            'validation_errors' => [], 'status' => 'staged',
        ]);
        try {
            DB::table('participant_evidence_envelopes')->where('id', $envelope->id)->delete();
            $this->fail('Expected PostgreSQL participant-evidence trigger rejection.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'PG extension tenant',
            'slug' => 'pg-extension-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'PG user',
            'email' => 'pg-extension-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'PG-'.Str::upper(Str::random(5)),
            'protocol_number' => 'PG-P-'.Str::upper(Str::random(8)), 'title' => 'PG extensions',
            'sponsor_name' => 'Sponsor', 'status' => 'draft', 'created_by' => $user->id,
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => null,
            'role' => StudyRole::DataManager, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01',
            'name' => 'PG site', 'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PG-SUBJECT', 'status' => 'enrolled', 'created_by' => $user->id,
        ]);
        $integration = ClinicalIntegration::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'study_id' => $study->id,
            'study_site_id' => $site->id, 'name' => 'PG participant gateway',
            'type' => 'participant_gateway', 'key_id' => 'clinic_'.Str::lower(Str::random(24)),
            'shared_secret' => Str::random(64), 'status' => 'active', 'allowed_resource_types' => [],
        ]);

        return [$study, $site, $subject, $user, $integration];
    }
}
