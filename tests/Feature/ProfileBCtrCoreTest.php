<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\EmergencyUnblindDisclosure;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedStudyProfile;
use App\Models\RegulatoryClockEvent;
use App\Models\RegulatoryNotification;
use App\Models\RegulatorySubmissionReceipt;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\LoginMfaCodeNotification;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedProfileService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class ProfileBCtrCoreTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Clinical!Password2026';

    public function test_investigator_emergency_unblinding_requires_password_and_mfa_and_creates_immutable_reviewable_receipt(): void
    {
        config()->set('clinic.auth.mfa_required', true);
        Notification::fake();
        [$tenant, $study, $site, $subject, $grantor] = $this->domain();
        $investigator = $this->member($tenant, $study, StudyRole::Investigator, 'investigator@example.test', $site);
        $coordinator = $this->member($tenant, $study, StudyRole::StudyCoordinator, 'coordinator@example.test', $site);
        $reviewer = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'unblinded@example.test');
        $this->profile($study, ['ctr_pv' => true, 'rtms' => true]);
        $this->grant($study, $investigator, RegulatedAccessService::RTSM_BLINDED, $grantor, $site);
        $this->grant($study, $coordinator, RegulatedAccessService::RTSM_BLINDED, $grantor, $site);
        $this->grant($study, $reviewer, RegulatedAccessService::RTSM_UNBLINDED, $grantor);
        $randomization = $this->allocation($study, $site, $subject, $reviewer);

        $this->actingAs($coordinator)->postJson("/regulated/allocations/{$randomization->id}/emergency-unblind/challenge", [
            'password' => self::PASSWORD,
        ])->assertForbidden();
        $this->actingAs($investigator)->postJson("/regulated/allocations/{$randomization->id}/emergency-unblind/challenge", [
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $challengeResponse = $this->actingAs($investigator)->postJson("/regulated/allocations/{$randomization->id}/emergency-unblind/challenge", [
            'password' => self::PASSWORD,
        ])->assertOk()->assertJsonPath('mfa_required', true);
        $challengeUuid = $challengeResponse->json('challenge_uuid');
        $code = Notification::sent($investigator, LoginMfaCodeNotification::class)->sole()->code;
        $base = [
            'password' => self::PASSWORD,
            'reason' => 'Immediate treatment identification is necessary for emergency medical care.',
            'emergency_attestation' => true,
        ];
        $this->actingAs($investigator)->postJson("/regulated/allocations/{$randomization->id}/emergency-unblind", $base)
            ->assertUnprocessable()->assertJsonValidationErrors('mfa_code');
        $response = $this->actingAs($investigator)->postJson("/regulated/allocations/{$randomization->id}/emergency-unblind", [
            ...$base,
            'mfa_challenge_uuid' => $challengeUuid,
            'mfa_code' => $code,
        ])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('allocation_reference', 'RND-0001')
            ->assertJsonPath('treatment_arm', 'Active 50 mg')
            ->assertJsonPath('disclosure.reauthentication_method', 'password+mfa')
            ->assertJsonPath('disclosure.mfa_verified', true)
            ->assertJsonPath('disclosure.retrospective_review_status', 'pending')
            ->assertJsonMissingPath('disclosure.reason');

        $disclosure = EmergencyUnblindDisclosure::query()->sole();
        $this->assertSame('unblinded', $randomization->fresh()->status);
        $this->assertNotSame($base['reason'], DB::table('regulated_emergency_unblind_disclosures')->value('reason'));
        $this->assertSame($disclosure->uuid, $response->json('disclosure.uuid'));
        $audit = AuditEvent::query()->where('event_type', 'rtms.emergency_unblind_disclosed')->sole();
        $this->assertStringNotContainsString('Active 50 mg', json_encode($audit->payload, JSON_THROW_ON_ERROR));

        $this->actingAs($investigator)->postJson("/regulated/emergency-unblind/{$disclosure->id}/review", [
            'decision' => 'accepted',
            'notes' => 'The investigator cannot independently review the emergency disclosure.',
        ])->assertForbidden();
        $this->actingAs($reviewer)->postJson("/regulated/emergency-unblind/{$disclosure->id}/review", [
            'decision' => 'accepted',
            'notes' => 'Emergency rationale and access trail were reviewed against the protocol.',
        ])->assertCreated()->assertJsonPath('decision', 'accepted')->assertJsonMissingPath('notes');
        $this->assertSame('reviewed', $disclosure->fresh()->retrospective_review_status);
        $this->actingAs($reviewer)->postJson("/regulated/emergency-unblind/{$disclosure->id}/review", [
            'decision' => 'accepted',
            'notes' => 'A duplicate retrospective decision must not be accepted by the ledger.',
        ])->assertUnprocessable()->assertJsonValidationErrors('review');

        try {
            $disclosure->update(['payload_sha256' => str_repeat('f', 64)]);
            $this->fail('Expected immutable disclosure exception.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
    }

    public function test_ctis_companion_derives_clocks_and_requires_owner_ack_independent_approval_and_manual_receipt(): void
    {
        [$tenant, $study, , , $grantor] = $this->domain();
        $creator = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'regulatory-a@example.test');
        $owner = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'regulatory-owner@example.test');
        $approver = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'regulatory-b@example.test');
        $outsiderTenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'Other Sponsor', 'slug' => 'other-'.Str::lower(Str::random(6)), 'status' => 'active',
        ]);
        $outsider = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $outsiderTenant->id, 'name' => 'Outsider',
            'email' => 'outsider@example.test', 'password' => Hash::make(self::PASSWORD),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active',
        ]);
        $this->profile($study, ['ctr_pv' => true]);
        $startedAt = now('UTC')->subDay()->startOfHour();
        $payload = [
            'reference_number' => 'SB-2026-0001',
            'notification_type' => 'serious_breach',
            'summary' => 'A potentially serious breach requires documented sponsor assessment and follow-up.',
            'clock_started_at' => $startedAt->toIso8601String(),
            'deadline_at' => now()->addYear()->toIso8601String(),
            'owner_id' => $owner->id,
        ];

        $this->actingAs($outsider)->postJson("/regulated/studies/{$study->id}/ctis-notifications", $payload)->assertForbidden();
        $this->actingAs($creator)->postJson("/regulated/studies/{$study->id}/ctis-notifications", $payload)
            ->assertCreated()->assertJsonPath('status', 'open')
            ->assertJsonPath('deadline_policy_version', 'eu-ctr-companion-v1')
            ->assertJsonMissingPath('summary')->assertJsonMissingPath('deadline_policy_snapshot');
        $notification = RegulatoryNotification::query()->sole();
        $this->assertSame(7.0, $notification->clock_started_at->diffInDays($notification->deadline_at));
        $this->assertSame('derived_calendar_days', $notification->deadline_policy_snapshot['deadline_mode']);
        $this->assertFalse($notification->deadline_policy_snapshot['automatic_submission']);

        $this->actingAs($approver)->postJson("/regulated/ctis-notifications/{$notification->id}/acknowledge", [
            'notes' => 'Only the assigned owner may acknowledge this work item.',
        ])->assertForbidden();
        $this->actingAs($owner)->postJson("/regulated/ctis-notifications/{$notification->id}/acknowledge", [
            'notes' => 'Regulatory owner accepted responsibility for this deadline.',
        ])->assertCreated()->assertJsonPath('event_type', 'owner_acknowledged');
        $this->actingAs($owner)->postJson("/regulated/ctis-notifications/{$notification->id}/acknowledge", [
            'notes' => 'A repeated acknowledgement must not create duplicate evidence.',
        ])->assertUnprocessable()->assertJsonValidationErrors('acknowledgement');

        $this->actingAs($creator)->postJson("/regulated/ctis-notifications/{$notification->id}/escalate", [
            'escalation_level' => 'warning', 'notes' => 'Submission preparation is approaching the internal threshold.',
        ])->assertCreated()->assertJsonPath('escalation_level', 'warning');
        $this->actingAs($creator)->postJson("/regulated/ctis-notifications/{$notification->id}/escalate", [
            'escalation_level' => 'warning', 'notes' => 'The escalation level cannot be repeated or reduced.',
        ])->assertUnprocessable()->assertJsonValidationErrors('escalation_level');
        $this->actingAs($approver)->postJson("/regulated/ctis-notifications/{$notification->id}/escalate", [
            'escalation_level' => 'urgent', 'notes' => 'Regulatory review is now urgent and must be completed promptly.',
        ])->assertCreated()->assertJsonPath('escalation_level', 'urgent');

        $package = ['structured_form' => ['breach_category' => 'data_integrity'], 'documents' => [['sha256' => str_repeat('a', 64)]]];
        $this->actingAs($creator)->postJson("/regulated/ctis-notifications/{$notification->id}/package", ['package' => $package])
            ->assertOk()->assertJsonPath('status', 'prepared')->assertJsonMissingPath('package_payload');
        $notification->refresh();
        $this->assertSame(hash('sha256', CanonicalJson::encode($notification->package_payload)), $notification->package_sha256);
        $this->actingAs($creator)->postJson("/regulated/ctis-notifications/{$notification->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/ctis-notifications/{$notification->id}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        try {
            $notification->fresh()->update(['status' => 'accepted', 'accepted_at' => now()]);
            $this->fail('Expected receipt-gated acceptance exception.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        $receiptPayload = [
            'external_reference' => 'CTIS-MANUAL-ACK-7788',
            'submitted_at' => now()->subMinute()->toIso8601String(),
            'receipt_evidence' => ['screen_capture_sha256' => str_repeat('b', 64), 'operator_confirmation' => true],
        ];
        $this->actingAs($owner)->postJson("/regulated/ctis-notifications/{$notification->id}/manual-receipt", $receiptPayload)
            ->assertOk()->assertJsonPath('status', 'accepted')->assertJsonMissingPath('package_payload');
        $this->assertSame('ctis_manual', RegulatorySubmissionReceipt::query()->sole()->submission_channel);
        $this->assertCount(3, RegulatoryClockEvent::query()->where('notification_id', $notification->id)->get());
        $this->actingAs($owner)->postJson("/regulated/ctis-notifications/{$notification->id}/manual-receipt", $receiptPayload)
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        try {
            RegulatorySubmissionReceipt::query()->sole()->delete();
            $this->fail('Expected immutable manual receipt exception.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->actingAs($creator)->postJson("/regulated/studies/{$study->id}/ctis-notifications", [
            'reference_number' => 'ASR-2026',
            'notification_type' => 'asr',
            'summary' => 'Annual safety report entry without a sponsor calendar deadline must fail closed.',
            'clock_started_at' => now()->toIso8601String(),
            'owner_id' => $owner->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('deadline_at');

        $this->assertTrue(app(AuditChainVerifier::class)->verify($tenant)['valid']);
        $this->assertNotNull($grantor);
    }

    #[Group('postgres')]
    public function test_postgres_rejects_raw_emergency_disclosure_mutation(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL integrity test.');
        }
        config()->set('clinic.auth.mfa_required', false);
        [$tenant, $study, $site, $subject, $grantor] = $this->domain();
        $investigator = $this->member($tenant, $study, StudyRole::Investigator, 'pg-investigator@example.test', $site);
        $reviewer = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pg-unblinded@example.test');
        $this->profile($study, ['ctr_pv' => true, 'rtms' => true]);
        $this->grant($study, $investigator, RegulatedAccessService::RTSM_BLINDED, $grantor, $site);
        $randomization = $this->allocation($study, $site, $subject, $reviewer);
        $this->actingAs($investigator)->postJson("/regulated/allocations/{$randomization->id}/emergency-unblind", [
            'password' => self::PASSWORD,
            'reason' => 'Emergency treatment decision requires immediate investigator code break.',
            'emergency_attestation' => true,
        ])->assertOk();
        $disclosure = EmergencyUnblindDisclosure::query()->sole();

        $this->expectException(QueryException::class);
        DB::table('regulated_emergency_unblind_disclosures')->where('id', $disclosure->id)->update([
            'payload_sha256' => str_repeat('0', 64),
        ]);
    }

    #[Group('postgres')]
    public function test_postgres_rejects_ctis_acceptance_without_manual_receipt(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL integrity test.');
        }
        [$tenant, $study] = $this->domain();
        $creator = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'pg-regulatory@example.test');
        $owner = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'pg-owner@example.test');
        $this->profile($study, ['ctr_pv' => true]);
        $this->actingAs($creator)->postJson("/regulated/studies/{$study->id}/ctis-notifications", [
            'reference_number' => 'PG-SB-0001',
            'notification_type' => 'serious_breach',
            'summary' => 'PostgreSQL must reject bypassing the controlled CTIS companion lifecycle.',
            'clock_started_at' => now()->subHour()->toIso8601String(),
            'owner_id' => $owner->id,
        ])->assertCreated();
        $notification = RegulatoryNotification::query()->sole();

        $this->expectException(QueryException::class);
        DB::table('regulated_ctis_notifications')->where('id', $notification->id)->update([
            'status' => 'accepted', 'accepted_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function domain(): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'CTR Sponsor', 'slug' => 'ctr-'.Str::lower(Str::random(6)), 'status' => 'active',
        ]);
        $grantor = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Grant Approver',
            'email' => Str::lower(Str::random(6)).'@grantor.test', 'password' => Hash::make(self::PASSWORD),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'code' => 'CTR-'.Str::upper(Str::random(5)),
            'protocol_number' => 'CTR-P-'.Str::upper(Str::random(6)), 'title' => 'CTR core test',
            'sponsor_name' => 'CTR Sponsor', 'status' => 'active', 'released_at' => now(), 'created_by' => $grantor->id,
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $grantor->id, 'study_site_id' => null,
            'role' => StudyRole::SponsorAdmin, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);
        $site = StudySite::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'code' => 'PL01', 'name' => 'Site PL01',
            'country_code' => 'PL', 'status' => 'active', 'timezone' => 'Europe/Warsaw', 'activated_at' => now(),
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'subject_key' => 'PL01-001', 'randomization_number' => 'RND-0001', 'status' => 'randomized',
            'screened_at' => now(), 'enrolled_at' => now(), 'created_by' => $grantor->id,
        ]);

        return [$tenant, $study, $site, $subject, $grantor];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role, string $email, ?StudySite $site = null): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $email,
            'email' => $email, 'password' => Hash::make(self::PASSWORD),
            'tenant_role' => TenantRole::Member, 'status' => 'active', 'email_verified_at' => now(),
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => $site?->id,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(), 'training_expires_at' => now()->addYear(),
        ]);

        return $user;
    }

    private function profile(Study $study, array $features): RegulatedStudyProfile
    {
        if (($features['rtms'] ?? false) || ($features['imp_accountability'] ?? false)) {
            $features['ctr_pv'] = true;
        }
        [$configurer, $approver] = $this->trustManagers($study);
        $profile = app(RegulatedProfileService::class)->configure($study, $configurer, 'B', array_merge([
            'ctr_pv' => false, 'e2b_r3' => false, 'rtms' => false,
            'imp_accountability' => false, 'mdr' => false, 'ivdr' => false,
        ], $features));

        return app(RegulatedProfileService::class)->activate($profile, $approver);
    }

    private function grant(Study $study, User $user, string $scope, User $approver, ?StudySite $site = null): RegulatedAccessGrant
    {
        [$requester, $checker] = $this->trustManagers($study);
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $user, $requester, [
            'study_site_id' => $site?->id, 'scope' => $scope,
            'training_evidence_reference' => 'test-lms:evidence:'.$user->id.':'.$scope,
            'expires_at' => now()->addYear(),
        ]);

        return app(RegulatedProfileService::class)->approveGrant($grant, $checker, self::PASSWORD);
    }

    /** @return array{User,User} */
    private function trustManagers(Study $study): array
    {
        $managers = StudyMembership::query()->with('user')->where('study_id', $study->id)
            ->whereNull('study_site_id')->where('is_active', true)
            ->whereIn('role', [StudyRole::SponsorAdmin, StudyRole::DataManager])->get()->pluck('user');
        if ($managers->count() < 2) {
            $managers->push($this->member(
                Tenant::query()->findOrFail($study->tenant_id),
                $study,
                StudyRole::DataManager,
                'trust-manager-'.Str::random(8).'@example.test',
            ));
        }

        return [$managers->values()[0], $managers->values()[1]];
    }

    private function allocation(Study $study, StudySite $site, Subject $subject, User $actor): RtmsRandomization
    {
        $kit = RtmsKit::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'study_site_id' => $site->id,
            'kit_code' => 'KIT-001', 'blinded_label' => 'Treatment pack 001', 'treatment_arm' => 'Active 50 mg',
            'lot_number' => 'LOT-A', 'expires_at' => today()->addYear(), 'status' => 'available',
        ]);

        $allocation = RtmsRandomization::query()->create([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'subject_id' => $subject->id,
            'study_site_id' => $site->id, 'kit_id' => $kit->id, 'randomization_number' => 'RND-0001',
            'stratification' => ['age_group' => 'adult'], 'treatment_arm' => 'Active 50 mg',
            'allocation_method' => 'fefo_dispensing_not_randomization', 'status' => 'dispensed',
            'randomized_at' => now(), 'randomized_by' => $actor->id,
        ]);
        $kit->update(['status' => 'dispensed']);

        return $allocation;
    }
}
