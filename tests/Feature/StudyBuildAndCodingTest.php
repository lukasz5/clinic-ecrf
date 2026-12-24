<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\CrfForm;
use App\Models\MedicalCodingAssignment;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\TerminologyRelease;
use App\Models\User;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class StudyBuildAndCodingTest extends TestCase
{
    use RefreshDatabase;

    public function test_study_build_is_server_generated_hashed_and_independently_approved(): void
    {
        [$tenant, $study] = $this->domain();
        $maker = $this->member($tenant, $study, StudyRole::DataManager, 'build-maker@example.test');
        $checker = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'build-checker@example.test');
        $schema = ['version' => 'clinic-crf.v1', 'fields' => [[
            'path' => 'vitals.pulse', 'label' => 'Pulse', 'type' => 'integer', 'min' => 20, 'max' => 250,
        ]]];
        CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'VITALS',
            'name' => 'Vital signs', 'version' => 1, 'status' => 'published',
            'schema_definition' => $schema, 'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'created_by' => $maker->id, 'published_by' => $checker->id, 'published_at' => now(),
        ]);

        $this->actingAs($maker)->postJson("/clinical-extensions/studies/{$study->id}/study-builds", [
            'manifest' => ['attacker_controlled' => true],
        ])->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('manifest.contract', 'clinic-study-build.v1')
            ->assertJsonPath('manifest.counts.forms', 1)
            ->assertJsonMissingPath('manifest.attacker_controlled');
        $release = StudyBuildRelease::query()->sole();
        $this->assertSame(hash('sha256', CanonicalJson::encode($release->manifest)), $release->manifest_sha256);

        $this->actingAs($maker)->postJson("/clinical-extensions/study-builds/{$release->id}/approve", [
            'password' => 'secret-pass',
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($checker)->postJson("/clinical-extensions/study-builds/{$release->id}/approve", [
            'password' => 'wrong',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->actingAs($checker)->postJson("/clinical-extensions/study-builds/{$release->id}/approve", [
            'password' => 'secret-pass',
        ])->assertOk()->assertJsonPath('status', 'approved');

        try {
            $release->fresh()->update(['manifest_sha256' => str_repeat('f', 64)]);
            $this->fail('Expected immutable study build exception.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
    }

    public function test_medical_coding_uses_approved_release_and_independent_review_without_exposing_terms(): void
    {
        [$tenant, $study, $site, $subject] = $this->domain(withSubject: true);
        $coder = $this->member($tenant, $study, StudyRole::MedicalCoder, 'coder-a@example.test');
        $reviewer = $this->member($tenant, $study, StudyRole::MedicalCoder, 'coder-b@example.test');
        $event = SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(), 'subject_id' => $subject->id, 'event_number' => 'AE-001',
            'type' => 'ae', 'term' => 'Severe headache after administration', 'narrative' => 'Source note',
            'severity' => 'severe', 'serious' => false, 'onset_at' => now()->subHour(),
            'status' => 'open', 'reported_by' => $coder->id,
        ]);

        $payload = [
            'standard' => 'meddra', 'version' => '29.0', 'language' => 'en',
            'publisher' => 'Licensed terminology provider',
            'source_uri' => 'https://terminology.example.test/releases/29.0',
            'content_sha256' => str_repeat('a', 64),
            'license_evidence_reference' => 'LICENSE-CONTRACT-2026-0042',
        ];
        $this->actingAs($coder)->postJson("/clinical-extensions/studies/{$study->id}/terminology-releases", $payload)
            ->assertCreated()->assertJsonPath('status', 'draft')
            ->assertJsonMissingPath('license_evidence_reference');
        $release = TerminologyRelease::query()->sole();
        $this->assertNotSame(
            $payload['license_evidence_reference'],
            \DB::table('terminology_releases')->where('id', $release->id)->value('license_evidence_reference'),
        );
        $this->actingAs($coder)->postJson("/clinical-extensions/terminology-releases/{$release->id}/approve", [
            'password' => 'secret-pass',
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($reviewer)->postJson("/clinical-extensions/terminology-releases/{$release->id}/approve", [
            'password' => 'secret-pass',
        ])->assertOk()->assertJsonPath('status', 'approved');

        $coding = [
            'terminology_release_id' => $release->id,
            'source_type' => 'safety_event', 'source_id' => $event->id, 'source_field' => 'term',
            'code' => '10019211', 'preferred_term' => 'Headache',
            'code_metadata' => [
                'lookup_evidence_sha256' => str_repeat('b', 64),
                'level' => 'PT', 'adapter_version' => 'licensed-adapter-2.1',
            ],
            'rationale' => 'Human review of the source verbatim term.',
        ];
        $this->actingAs($coder)->postJson("/clinical-extensions/studies/{$study->id}/coding-assignments", $coding)
            ->assertCreated()->assertJsonPath('status', 'proposed')->assertJsonPath('code', '10019211')
            ->assertJsonMissingPath('source_term')->assertJsonMissingPath('preferred_term')->assertJsonMissingPath('rationale');
        $assignment = MedicalCodingAssignment::query()->sole();
        $this->assertSame(hash('sha256', $event->term), $assignment->source_term_sha256);
        $this->assertNotSame(
            $event->term,
            \DB::table('medical_coding_assignments')->where('id', $assignment->id)->value('source_term'),
        );
        $this->actingAs($coder)->postJson("/clinical-extensions/coding-assignments/{$assignment->id}/review", [
            'decision' => 'approved', 'password' => 'secret-pass',
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($reviewer)->postJson("/clinical-extensions/coding-assignments/{$assignment->id}/review", [
            'decision' => 'approved', 'password' => 'secret-pass',
        ])->assertOk()->assertJsonPath('status', 'approved');

        $this->actingAs($coder)->postJson("/clinical-extensions/studies/{$study->id}/coding-assignments", [
            ...$coding, 'code' => '10019212', 'preferred_term' => 'Migraine',
        ])->assertCreated()->assertJsonPath('version', 2);
        $replacement = MedicalCodingAssignment::query()->where('version', 2)->sole();
        $this->actingAs($reviewer)->postJson("/clinical-extensions/coding-assignments/{$replacement->id}/review", [
            'decision' => 'approved', 'password' => 'secret-pass',
        ])->assertOk();
        $this->assertSame('superseded', $assignment->fresh()->status);
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
    }

    private function domain(bool $withSubject = false): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Build tenant',
            'slug' => 'build-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Owner',
            'email' => 'owner-'.Str::random(8).'@example.test', 'password' => 'secret-pass',
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'BUILD-'.Str::upper(Str::random(5)),
            'protocol_number' => 'PROT-'.Str::upper(Str::random(8)), 'title' => 'Controlled study build',
            'phase' => 'III', 'sponsor_name' => 'Sponsor', 'status' => 'draft',
            'protocol_version' => 1, 'settings' => ['design' => 'parallel'], 'created_by' => $owner->id,
        ]);
        if (! $withSubject) {
            return [$tenant, $study];
        }
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL-01',
            'name' => 'Site 01', 'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'SUBJ-001', 'status' => 'enrolled', 'screened_at' => now()->subDay(),
            'enrolled_at' => now()->subHours(20), 'created_by' => $owner->id,
        ]);

        return [$tenant, $study, $site, $subject];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role, string $email): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'name' => $role->value, 'email' => $email, 'password' => 'secret-pass',
            'tenant_role' => TenantRole::Member, 'status' => 'active',
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'role' => $role,
            'is_active' => true, 'training_confirmed_at' => now(), 'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now(), 'access_review_due_at' => now()->addMonths(3),
        ]);

        return $user;
    }
}
