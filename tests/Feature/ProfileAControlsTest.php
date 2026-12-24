<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Models\AccessReviewItem;
use App\Models\ConsentDocument;
use App\Models\CrfForm;
use App\Models\CrfFormInstance;
use App\Models\ProtocolAmendment;
use App\Models\ProtocolDeviation;
use App\Models\ReconsentTask;
use App\Models\SoftFreeze;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\SubjectVisit;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Clinical\ClinicalAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class ProfileAControlsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->group(function (): void {
            require base_path('routes/profile-a.php');
        });
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    public function test_amendment_lifecycle_creates_reconsent_worklist_and_blocks_capture_until_decision(): void
    {
        $fixture = $this->fixture();
        $study = $fixture['study'];
        $creator = $fixture['creator'];
        $approver = $fixture['approver'];
        $coordinator = $fixture['coordinator'];
        $subject = $fixture['subject'];
        $instance = $fixture['instance'];
        $newIcf = $fixture['newIcf'];

        $payload = $this->amendmentPayload($study, $newIcf);
        $this->actingAs($creator)->post(route('profile-a.amendments.store', $study), $payload)
            ->assertRedirect();
        $amendment = ProtocolAmendment::query()->sole();
        $this->assertSame('draft', $amendment->status);
        $this->assertContains('title', array_column($amendment->diff, 'path'));

        $this->actingAs($creator)->post(route('profile-a.amendments.transition', $amendment), [
            'target_status' => 'test',
            'reason' => 'Automated and manual test evidence completed',
        ])->assertRedirect();
        $this->actingAs($creator)->postJson(route('profile-a.amendments.transition', $amendment), [
            'target_status' => 'uat',
            'reason' => 'Attempted self approval of UAT evidence',
        ])->assertUnprocessable()->assertJsonValidationErrors('approver');
        $this->actingAs($approver)->post(route('profile-a.amendments.transition', $amendment), [
            'target_status' => 'uat',
            'reason' => 'Independent UAT acceptance evidence reviewed',
        ])->assertRedirect();
        $this->actingAs($approver)->post(route('profile-a.amendments.transition', $amendment), [
            'target_status' => 'production',
            'reason' => 'Controlled production promotion approved after UAT',
            'password' => 'Clinical!Password2026',
        ])->assertRedirect();

        $this->assertSame(2, $study->fresh()->protocol_version);
        $this->assertSame('Profile A amended protocol', $study->fresh()->title);
        $this->assertSame('production', $amendment->fresh()->status);
        $task = ReconsentTask::query()->sole();
        $this->assertSame('pending', $task->status);
        $this->assertSame($subject->id, $task->subject_id);
        $this->assertDatabaseHas('audit_events', ['event_type' => 'protocol_amendment.transitioned', 'study_id' => $study->id]);

        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'data' => ['value' => 'blocked'], 'expected_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('operational_state');

        $decisionAt = now()->subMinute();
        $this->actingAs($coordinator)->post("/subjects/{$subject->id}/consents", [
            'consent_document_id' => $newIcf->id,
            'status' => 'given',
            'method' => 'paper',
            'decision_at' => $decisionAt->toIso8601String(),
            'effective_at' => $decisionAt->toIso8601String(),
            'notes' => 'Participant received and accepted the amended ICF.',
        ])->assertRedirect();
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertNotNull($task->fresh()->subject_consent_id);
        $this->assertTerminalMutationRejected(
            fn () => $task->fresh()->update(['status' => 'pending']),
            'Terminal re-consent tasks are immutable.',
        );
        $this->assertTerminalMutationRejected(
            fn () => $amendment->fresh()->update(['title' => 'Forbidden retrospective amendment']),
            'Production protocol amendments are immutable.',
        );

        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'data' => ['value' => 'allowed'], 'expected_revision' => 0,
        ])->assertOk()->assertJsonPath('revision', 1);
        $this->actingAs($creator)->get(route('profile-a.index', $study))
            ->assertOk()->assertSee('Ponowne zgody uczestników')->assertSee('Odchylenia od protokołu');
    }

    public function test_soft_freeze_blocks_form_changes_until_audited_release(): void
    {
        $fixture = $this->fixture();
        $study = $fixture['study'];
        $creator = $fixture['creator'];
        $coordinator = $fixture['coordinator'];
        $instance = $fixture['instance'];

        $this->actingAs($creator)->post(route('profile-a.soft-freezes.store', $study), [
            'scope_type' => 'form',
            'crf_form_instance_id' => $instance->id,
            'reason' => 'Interim data cleaning snapshot is under review',
        ])->assertRedirect();
        $freeze = SoftFreeze::query()->sole();

        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'data' => ['value' => 'blocked'], 'expected_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('soft_freeze');

        $this->actingAs($creator)->post(route('profile-a.soft-freezes.release', $freeze), [
            'reason' => 'Interim review completed and documented without findings',
        ])->assertRedirect();
        $this->assertSame('released', $freeze->fresh()->status);
        $this->assertTerminalMutationRejected(
            fn () => $freeze->fresh()->update(['reason' => 'Forbidden retrospective edit']),
            'Released soft freezes are immutable.',
        );
        $this->assertTerminalMutationRejected(
            fn () => $freeze->fresh()->delete(),
            'Released soft freezes cannot be deleted.',
        );
        $this->actingAs($coordinator)->putJson("/form-instances/{$instance->id}", [
            'data' => ['value' => 'released'], 'expected_revision' => 0,
        ])->assertOk();
        $this->assertDatabaseHas('audit_events', ['event_type' => 'data.soft_freeze_released']);
    }

    public function test_all_terminal_reconsent_outcomes_are_immutable_at_model_boundary(): void
    {
        foreach (['completed', 'declined', 'cancelled', 'rejected'] as $status) {
            $task = new ReconsentTask;
            $task->setRawAttributes(['id' => -1, 'status' => $status], true);
            $task->exists = true;
            $task->status = 'pending';

            $this->assertTerminalMutationRejected(
                fn () => $task->save(),
                'Terminal re-consent tasks are immutable.',
            );
        }
    }

    public function test_deviation_workflow_enforces_scope_assignment_priority_and_status_transitions(): void
    {
        $fixture = $this->fixture();
        $study = $fixture['study'];
        $subject = $fixture['subject'];
        $coordinator = $fixture['coordinator'];
        $creator = $fixture['creator'];

        $this->actingAs($coordinator)->post(route('profile-a.deviations.store', $study), [
            'subject_id' => $subject->id,
            'category' => 'visit_window',
            'title' => 'Baseline visit outside protocol window',
            'description' => 'The baseline visit was completed one day after the allowed protocol window.',
            'priority' => 'high',
            'detected_at' => now()->subDay()->toIso8601String(),
            'due_at' => now()->addDays(5)->toIso8601String(),
            'assigned_to' => $creator->id,
        ])->assertRedirect();
        $deviation = ProtocolDeviation::query()->sole();
        $this->assertSame('DEV-00001', $deviation->deviation_number);
        $this->assertSame($fixture['site']->id, $deviation->study_site_id);

        $this->actingAs($creator)->patchJson(route('profile-a.deviations.update', $deviation), [
            'status' => 'resolved',
            'resolution_notes' => 'Immediate resolution is not a valid transition.',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');
        foreach ([
            ['status' => 'triaged', 'corrective_action' => 'Site retraining and visit window reminder initiated.'],
            ['status' => 'in_progress', 'corrective_action' => 'Training completion evidence collected from the site.'],
            ['status' => 'resolved', 'resolution_notes' => 'Training verified and no participant safety impact identified.'],
            ['status' => 'closed', 'resolution_notes' => 'CAPA effectiveness check completed and approved.'],
        ] as $change) {
            $this->actingAs($creator)->patch(route('profile-a.deviations.update', $deviation), $change)->assertRedirect();
            $deviation->refresh();
        }
        $this->assertSame('closed', $deviation->status);
        $this->assertNotNull($deviation->resolved_at);
        $this->assertNotNull($deviation->closed_at);
        $this->actingAs($creator)->patchJson(route('profile-a.deviations.update', $deviation), [
            'priority' => 'critical',
            'due_at' => now()->addDay()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertTerminalMutationRejected(
            fn () => $deviation->fresh()->update(['priority' => 'critical']),
            'Closed protocol deviations are immutable.',
        );
    }

    public function test_overdue_access_review_fails_closed_and_independent_decision_restores_access(): void
    {
        $fixture = $this->fixture();
        $study = $fixture['study'];
        $creator = $fixture['creator'];
        $coordinator = $fixture['coordinator'];
        $access = app(ClinicalAccessService::class);

        $this->actingAs($creator)->post(route('profile-a.access-reviews.store', $study), [
            'name' => 'Annual access recertification',
            'period_start' => now()->subYear()->toDateString(),
            'period_end' => now()->toDateString(),
            'due_at' => now()->addDay()->toIso8601String(),
            'next_review_due_at' => now()->addYear()->toIso8601String(),
        ])->assertRedirect();
        $coordinatorItem = AccessReviewItem::query()->whereHas('membership', fn ($query) => $query->where('user_id', $coordinator->id))->sole();
        $creatorItem = AccessReviewItem::query()->whereHas('membership', fn ($query) => $query->where('user_id', $creator->id))->sole();
        $approverItem = AccessReviewItem::query()->whereHas('membership', fn ($query) => $query->where('user_id', $fixture['approver']->id))->sole();

        $this->actingAs($fixture['approver'])->postJson(route('profile-a.access-review-items.decide', $creatorItem), [
            'decision' => 'revoke',
            'notes' => 'Attempt to revoke the final global Sponsor Admin delegation.',
        ])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->actingAs($fixture['approver'])->post(route('profile-a.access-review-items.decide', $creatorItem), [
            'decision' => 'retain',
            'notes' => 'Independent review confirms the global Sponsor Admin delegation.',
        ])->assertRedirect();
        $this->actingAs($creator)->post(route('profile-a.access-review-items.decide', $approverItem), [
            'decision' => 'retain',
            'notes' => 'Independent review confirms the data management delegation.',
        ])->assertRedirect();

        Carbon::setTestNow(now()->addDays(2));
        $this->assertFalse($access->allowsStudy($coordinator, $study, 'study.read', $fixture['site']));
        $this->assertFalse($access->allowsStudy($coordinator, $study, 'data.capture', $fixture['site']));
        $this->actingAs($creator)->post(route('profile-a.access-review-items.decide', $coordinatorItem), [
            'decision' => 'retain',
            'notes' => 'Role, site scope, training and employment status independently verified.',
        ])->assertRedirect();
        $this->assertTrue($access->allowsStudy($coordinator->fresh(), $study, 'data.capture', $fixture['site']));
        $this->assertSame('retain', $coordinatorItem->fresh()->decision);
        $this->assertNotNull($coordinatorItem->fresh()->membership->last_access_reviewed_at);
        $this->assertSame('completed', $coordinatorItem->fresh()->campaign->status);
        $this->assertNotNull($coordinatorItem->fresh()->campaign->completed_at);
        Carbon::setTestNow();
    }

    public function test_expired_access_review_blocks_read_and_management_abilities(): void
    {
        $fixture = $this->fixture();
        $membership = StudyMembership::query()
            ->where('study_id', $fixture['study']->id)
            ->where('user_id', $fixture['creator']->id)
            ->sole();
        $membership->update([
            'last_access_reviewed_at' => now()->subYear(),
            'access_review_due_at' => now()->subSecond(),
        ]);

        $access = app(ClinicalAccessService::class);
        $this->assertFalse($access->allowsStudy($fixture['creator'], $fixture['study'], 'study.read'));
        $this->assertFalse($access->allowsStudy($fixture['creator'], $fixture['study'], 'study.manage'));
    }

    public function test_membership_owner_cannot_renew_or_expand_own_access_outside_review(): void
    {
        $fixture = $this->fixture();
        $membership = StudyMembership::query()
            ->where('study_id', $fixture['study']->id)
            ->where('user_id', $fixture['creator']->id)
            ->sole();
        $membership->update(['last_access_reviewed_at' => now()->subYear(), 'access_review_due_at' => now()->subDay()]);

        $this->actingAs($fixture['creator'])->putJson(route('memberships.update', $membership), [
            'role' => StudyRole::SponsorAdmin->value,
            'study_site_id' => null,
            'is_active' => true,
            'training_confirmed' => true,
            'training_expires_at' => now()->addYear()->toDateString(),
        ])->assertForbidden();

        $this->assertTrue($membership->fresh()->access_review_due_at->isPast());
    }

    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Profile A Tenant',
            'slug' => 'profile-a-'.Str::lower(Str::random(8)), 'status' => 'active',
        ]);
        $creator = $this->user($tenant, 'profile-a-creator@example.test');
        $approver = $this->user($tenant, 'profile-a-approver@example.test');
        $coordinator = $this->user($tenant, 'profile-a-coordinator@example.test');
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'PRA-'.Str::upper(Str::random(4)), 'protocol_number' => 'PRA-PROT-'.Str::upper(Str::random(4)),
            'title' => 'Profile A baseline protocol', 'sponsor_name' => 'Profile A Sponsor',
            'status' => 'active', 'protocol_version' => 1,
            'released_at' => now()->subMonth(), 'released_by' => $creator->id,
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'code' => 'PL01', 'name' => 'Profile A Site', 'country_code' => 'PL',
            'status' => 'active', 'timezone' => 'Europe/Warsaw',
            'activated_at' => now()->subMonth(), 'activated_by' => $creator->id,
        ]);
        $this->membership($study, $creator, StudyRole::SponsorAdmin);
        $this->membership($study, $approver, StudyRole::DataManager);
        $this->membership($study, $coordinator, StudyRole::StudyCoordinator, $site);

        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-0001', 'status' => 'active', 'screened_at' => now()->subMonth(),
            'enrolled_at' => now()->subWeeks(3), 'created_by' => $coordinator->id,
        ]);
        $oldIcf = ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'consent_type' => 'main_icf',
            'version' => '1.0', 'title' => 'Main ICF 1.0', 'document_sha256' => str_repeat('a', 64),
            'status' => 'retired', 'requires_reconsent' => false, 'effective_from' => now()->subMonths(2),
            'effective_to' => now()->subDay(),
            'created_by' => $creator->id, 'approved_by' => $approver->id, 'approved_at' => now()->subMonths(2),
        ]);
        $newIcf = ConsentDocument::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'consent_type' => 'main_icf',
            'version' => '2.0', 'title' => 'Main ICF 2.0', 'document_sha256' => str_repeat('b', 64),
            'status' => 'approved', 'requires_reconsent' => true, 'effective_from' => now()->subDay(),
            'supersedes_consent_document_id' => $oldIcf->id,
            'created_by' => $creator->id, 'approved_by' => $approver->id, 'approved_at' => now()->subDay(),
        ]);
        $subject->consents()->create([
            'uuid' => (string) Str::uuid(), 'consent_document_id' => $oldIcf->id,
            'consent_type' => 'main_icf', 'document_version' => '1.0',
            'document_sha256' => $oldIcf->document_sha256, 'status' => 'given', 'method' => 'paper',
            'decision_at' => now()->subMonth(), 'effective_at' => now()->subMonth(), 'recorded_by' => $coordinator->id,
        ]);
        $visit = SubjectVisit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'code' => 'BASE', 'name' => 'Baseline', 'sequence' => 1, 'status' => 'in_progress',
        ]);
        $schema = ['version' => 'clinic-crf.v1', 'fields' => [['path' => 'value', 'label' => 'Value', 'type' => 'string']]];
        $form = CrfForm::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'BASE', 'name' => 'Baseline',
            'version' => 1, 'status' => 'published', 'schema_definition' => $schema,
            'schema_sha256' => hash('sha256', CanonicalJson::encode($schema)),
            'published_at' => now(), 'published_by' => $approver->id,
        ]);
        $instance = CrfFormInstance::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id,
            'subject_visit_id' => $visit->id, 'crf_form_id' => $form->id,
            'status' => 'not_started', 'source' => 'manual',
        ]);

        return compact('tenant', 'creator', 'approver', 'coordinator', 'study', 'site', 'subject', 'oldIcf', 'newIcf', 'visit', 'form', 'instance');
    }

    private function amendmentPayload(Study $study, ConsentDocument $newIcf): array
    {
        return [
            'to_version' => 2,
            'title' => 'Profile A amended protocol',
            'summary' => 'Update visit procedures and participant information for the next protocol version.',
            'proposed_snapshot' => json_encode([
                'protocol_number' => $study->protocol_number,
                'protocol_version' => 2,
                'title' => 'Profile A amended protocol',
                'phase' => $study->phase,
                'therapeutic_area' => $study->therapeutic_area,
                'settings' => ['visit_window_days' => 3],
            ], JSON_THROW_ON_ERROR),
            'impact_analysis' => [
                'consent' => 'New participant information and renewed main consent are required.',
                'data_collection' => 'Visit window metadata changes; existing CRF schema remains compatible.',
                'safety' => 'No new safety signal or reporting clock impact identified.',
                'operations' => 'Sites require training and re-consent worklist completion.',
                'integrations' => 'No breaking change to inbound clinical mappings.',
            ],
            'risk_level' => 'high',
            'requires_reconsent' => 1,
            'reconsent_due_days' => 14,
            'consent_document_id' => $newIcf->id,
        ];
    }

    private function user(Tenant $tenant, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => 'member', 'status' => 'active', 'email_verified_at' => now(),
        ]);
    }

    private function membership(Study $study, User $user, StudyRole $role, ?StudySite $site = null): StudyMembership
    {
        return StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_confirmed_by' => $user->id, 'training_expires_at' => now()->addYear(),
            'last_access_reviewed_at' => now(), 'access_review_due_at' => now()->addYear(),
        ]);
    }

    private function assertTerminalMutationRejected(callable $mutation, string $message): void
    {
        try {
            $mutation();
            $this->fail('Expected terminal record mutation to be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
