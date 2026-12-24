<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\RegulatedArtifact;
use App\Models\RegulatedPlanVersion;
use App\Models\RegulatedSubmission;
use App\Models\RegulatedSubmissionReceipt;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\RegulatedProfileService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class DeviceRegulatoryEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config()->set('filesystems.default', 'local');
    }

    public function test_cip_and_psp_are_separated_by_active_regulated_profile_and_tenant(): void
    {
        [$tenant, $study, $creator] = $this->domain('C', ['mdr' => true]);

        $this->actingAs($creator)->postJson("/device-regulatory/studies/{$study->id}/plans", [
            'plan_type' => 'psp',
            'reference_code' => 'PSP-WRONG-001',
            'title' => 'Wrong profile performance study plan',
            'definition' => ['objective' => 'Must be rejected by profile boundary.'],
        ])->assertUnprocessable()->assertJsonValidationErrors('regulated_profile');

        $this->actingAs($creator)->postJson("/device-regulatory/studies/{$study->id}/plans", [
            'plan_type' => 'cip',
            'reference_code' => 'CIP-001',
            'title' => 'Clinical investigation plan',
            'definition' => ['design' => ['type' => 'confirmatory'], 'objective' => 'Evaluate safety and performance.'],
        ])->assertCreated()->assertJsonPath('plan_type', 'cip')->assertJsonPath('status', 'draft');

        $plan = RegulatedPlanVersion::query()->sole();
        $expected = hash('sha256', CanonicalJson::encode([
            'plan_type' => 'cip',
            'reference_code' => 'CIP-001',
            'title' => 'Clinical investigation plan',
            'definition' => ['design' => ['type' => 'confirmatory'], 'objective' => 'Evaluate safety and performance.'],
        ]));
        $this->assertSame($expected, $plan->definition_sha256);

        [, , $foreignAdmin] = $this->domain('C', ['mdr' => true]);
        $this->actingAs($foreignAdmin)->postJson("/device-regulatory/plans/{$plan->id}/endpoints", $this->endpointPayload())
            ->assertNotFound();
        $this->assertSame($tenant->id, $plan->study->tenant_id);
    }

    public function test_plan_to_manual_authority_receipt_vertical_is_fail_closed_and_audited(): void
    {
        [$tenant, $study, $creator, $approver] = $this->domain('C', ['mdr' => true]);
        $plan = $this->draftPlan($study, $creator, 'cip', 'CIP-100');

        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/endpoints", $this->endpointPayload())
            ->assertCreated()->assertJsonPath('endpoint_role', 'primary');
        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/jurisdictions", [
            'country_code' => 'pl',
            'authority_name' => 'Competent Authority Test Registry',
            'authority_identifier' => 'CA-PL-TEST',
            'regulatory_pathway' => 'mdr_article_62',
            'ethics_required' => true,
            'requirements' => ['language' => 'pl', 'submission_mode' => 'external_manual'],
        ])->assertCreated()->assertJsonPath('country_code', 'PL');

        $planDocument = $this->artifact($plan, $creator, 'plan_document', 'cip-100.pdf', 'application/pdf', 'signed-cip-version-100');
        Storage::disk('local')->assertExists($planDocument->storage_path);

        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/device-regulatory/plans/{$plan->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/endpoints", [
            ...$this->endpointPayload(), 'endpoint_code' => 'POST-APPROVAL',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $jurisdictionId = $plan->jurisdictions()->sole()->id;
        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/submissions", [
            'jurisdiction_id' => $jurisdictionId,
            'submission_type' => 'initial_application',
            'artifact_ids' => [$planDocument->id],
        ])->assertCreated()
            ->assertJsonPath('channel', 'manual_evidence')
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('package_manifest.official_transmission_performed', false);

        $submission = RegulatedSubmission::query()->sole();
        $this->assertSame(
            $submission->package_sha256,
            hash('sha256', CanonicalJson::encode($submission->package_manifest)),
        );
        $this->actingAs($creator)->postJson("/device-regulatory/submissions/{$submission->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/device-regulatory/submissions/{$submission->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $submittedAt = now()->subMinute();
        $this->actingAs($creator)->postJson("/device-regulatory/submissions/{$submission->id}/manual-submission", [
            'authority_reference' => 'EXT-PORTAL-CASE-2026-001',
            'submitted_at' => $submittedAt->toIso8601String(),
        ])->assertOk()->assertJsonPath('status', 'submitted')->assertJsonPath('channel', 'manual_evidence');

        try {
            DB::transaction(fn () => DB::table('regulated_submissions')
                ->where('id', $submission->id)
                ->update(['status' => 'accepted']));
            $this->fail('Database accepted a submission without an acceptance receipt.');
        } catch (QueryException) {
            $this->assertSame('submitted', $submission->fresh()->status);
        }

        $authorityEvidence = $this->artifact(
            $plan->fresh(),
            $approver,
            'authority_correspondence',
            'authority-ack.xml',
            'application/xml',
            '<ack case="EXT-PORTAL-CASE-2026-001" status="accepted"/>',
        );
        $this->actingAs($approver)->postJson("/device-regulatory/submissions/{$submission->id}/receipts", [
            'receipt_type' => 'acceptance',
            'artifact_id' => $authorityEvidence->id,
            'authority_reference' => 'ACK-PL-2026-001',
            'received_at' => now()->toIso8601String(),
            'payload' => ['result' => 'accepted', 'source' => 'external_authority_evidence'],
        ])->assertCreated()->assertJsonPath('receipt_type', 'acceptance');

        $receipt = RegulatedSubmissionReceipt::query()->sole();
        $this->assertSame('accepted', $submission->fresh()->status);
        $this->assertSame(64, strlen($receipt->receipt_sha256));
        $this->assertDatabaseHas('audit_events', ['event_type' => 'device_regulatory.receipt_recorded', 'study_id' => $study->id]);
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);

        $this->expectException(LogicException::class);
        $receipt->update(['authority_reference' => 'tampered']);
    }

    public function test_new_approved_plan_supersedes_previous_version_without_mutating_its_definition(): void
    {
        [, $study, $creator, $approver] = $this->domain('D', ['ivdr' => true]);
        $first = $this->readyPlan($study, $creator, $approver, 'psp', 'PSP-001', 'first-plan');
        $second = $this->readyPlan($study, $creator, $approver, 'psp', 'PSP-002', 'second-plan');

        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertSame($second->id, $first->fresh()->superseded_by_id);
        $this->assertSame('approved', $second->fresh()->status);
        $this->assertSame(1, RegulatedPlanVersion::query()->where('study_id', $study->id)->where('plan_type', 'psp')->where('status', 'approved')->count());
        $this->assertNotSame($first->definition_sha256, $second->definition_sha256);
    }

    private function readyPlan(Study $study, User $creator, User $approver, string $type, string $reference, string $content): RegulatedPlanVersion
    {
        $plan = $this->draftPlan($study, $creator, $type, $reference);
        $domain = $type === 'cip' ? 'performance' : 'analytical_performance';
        $pathway = $type === 'cip' ? 'mdr_article_62' : 'ivdr_article_58_1';
        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/endpoints", [
            ...$this->endpointPayload(), 'endpoint_domain' => $domain,
        ])->assertCreated();
        $this->actingAs($creator)->postJson("/device-regulatory/plans/{$plan->id}/jurisdictions", [
            'country_code' => 'DE', 'authority_name' => 'Authority Test',
            'regulatory_pathway' => $pathway, 'ethics_required' => true,
            'requirements' => ['language' => 'de'],
        ])->assertCreated();
        $this->artifact($plan, $creator, 'plan_document', $reference.'.pdf', 'application/pdf', $content);
        $this->actingAs($approver)->postJson("/device-regulatory/plans/{$plan->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        return $plan->fresh();
    }

    private function draftPlan(Study $study, User $creator, string $type, string $reference): RegulatedPlanVersion
    {
        $this->actingAs($creator)->postJson("/device-regulatory/studies/{$study->id}/plans", [
            'plan_type' => $type,
            'reference_code' => $reference,
            'title' => strtoupper($type).' controlled plan',
            'definition' => ['objective' => 'Controlled plan '.$reference, 'design' => ['type' => 'confirmatory']],
        ])->assertCreated();

        return RegulatedPlanVersion::query()->where('reference_code', $reference)->sole();
    }

    private function endpointPayload(): array
    {
        return [
            'endpoint_code' => 'PRIMARY-PERFORMANCE',
            'endpoint_role' => 'primary',
            'endpoint_domain' => 'performance',
            'unit' => '%',
            'definition' => [
                'objective' => 'Primary device performance',
                'assessment_method' => 'Protocol-defined validated method',
                'acceptance_criteria' => ['operator' => '>=', 'value' => 90],
            ],
        ];
    }

    private function artifact(
        RegulatedPlanVersion $plan,
        User $actor,
        string $type,
        string $name,
        string $mediaType,
        string $content,
    ): RegulatedArtifact {
        $this->actingAs($actor)->postJson("/device-regulatory/plans/{$plan->id}/artifacts", [
            'artifact_type' => $type,
            'original_name' => $name,
            'media_type' => $mediaType,
            'content_base64' => base64_encode($content),
            'content_sha256' => hash('sha256', $content),
        ])->assertCreated()->assertJsonMissingPath('storage_path');

        return RegulatedArtifact::query()->where('plan_version_id', $plan->id)->where('content_sha256', hash('sha256', $content))->sole();
    }

    private function domain(string $profileCode, array $features): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Device Regulatory Sponsor',
            'slug' => 'device-reg-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $creator = $this->admin($tenant, 'creator-'.Str::lower(Str::random(6)).'@example.test');
        $approver = $this->admin($tenant, 'approver-'.Str::lower(Str::random(6)).'@example.test');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'DEV-'.Str::upper(Str::random(6)), 'protocol_number' => 'P-'.Str::upper(Str::random(8)),
            'title' => 'Device regulated evidence study', 'sponsor_name' => $tenant->name,
            'status' => 'active', 'released_at' => now(), 'created_by' => $creator->id,
        ]);
        foreach ([[$creator, StudyRole::SponsorAdmin], [$approver, StudyRole::DataManager]] as [$manager, $role]) {
            StudyMembership::query()->create([
                'study_id' => $study->id,
                'user_id' => $manager->id,
                'study_site_id' => null,
                'role' => $role,
                'is_active' => true,
                'training_confirmed_at' => now()->subDay(),
                'training_expires_at' => now()->addYear(),
                'last_access_reviewed_at' => now()->subDay(),
                'access_review_due_at' => now()->addMonths(6),
            ]);
        }
        $profile = app(RegulatedProfileService::class)->configure($study, $creator, $profileCode, $features);
        app(RegulatedProfileService::class)->activate($profile, $approver);

        return [$tenant, $study, $creator, $approver];
    }

    private function admin(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'name' => $email, 'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }
}
