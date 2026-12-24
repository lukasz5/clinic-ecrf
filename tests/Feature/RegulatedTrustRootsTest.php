<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedAccessGrantEvent;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudyBuildRelease;
use App\Models\StudyMembership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedProfileService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegulatedTrustRootsTest extends TestCase
{
    use RefreshDatabase;

    public function test_profiles_builds_and_grants_have_independent_database_enforced_trust_roots(): void
    {
        [$tenant, $study] = $this->domain('trust');
        $configurer = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'configurer');
        $approver = $this->member($tenant, $study, StudyRole::DataManager, 'approver');
        $target = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'target');

        $this->expectQueryFailure(fn () => DB::table('regulated_study_profiles')->insert([
            'study_id' => $study->id, 'version' => 1, 'profile_code' => 'B',
            'features' => json_encode($this->features(ctr_pv: true, e2b: true), JSON_THROW_ON_ERROR),
            'status' => 'active', 'configured_by' => $configurer->id, 'activated_by' => $approver->id,
            'activated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->actingAs($configurer)->postJson("/regulated/studies/{$study->id}/profile", [
            'profile_code' => 'B', 'features' => $this->features(ctr_pv: true, e2b: true),
        ])->assertCreated()->assertJsonPath('status', 'draft');
        $profile = RegulatedStudyProfile::query()->sole();
        $this->actingAs($configurer)->postJson("/regulated/profiles/{$profile->id}/activate")
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/profiles/{$profile->id}/activate")
            ->assertOk()->assertJsonPath('status', 'active');

        $grantPayload = [
            'user_id' => $target->id,
            'scope' => RegulatedAccessService::PV_CASE,
            'training_evidence_reference' => 'LMS:PV:trust-root-initial',
            'expires_at' => now()->addYear()->toIso8601String(),
        ];
        $this->actingAs($configurer)->postJson("/regulated/studies/{$study->id}/access-grants", $grantPayload)
            ->assertCreated()->assertJsonPath('status', 'pending');
        $grant = RegulatedAccessGrant::query()->sole();
        $this->expectQueryFailure(fn () => DB::table('regulated_access_grants')->insert([
            'study_id' => $study->id, 'user_id' => $target->id, 'study_site_id' => null,
            'scope' => RegulatedAccessService::PV_CASE, 'status' => 'pending', 'is_active' => false,
            'training_evidence_reference' => 'duplicate-race-evidence', 'expires_at' => now()->addYear(),
            'requested_by' => $configurer->id, 'requested_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->actingAs($configurer)->postJson("/regulated/access-grants/{$grant->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->actingAs($approver)->postJson("/regulated/access-grants/{$grant->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame(['requested', 'approved'], $grant->events()->pluck('event_type')->all());

        $this->actingAs($configurer)->postJson("/regulated/access-grants/{$grant->id}/renew", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Annual controlled access renewal.',
            'training_evidence_reference' => 'LMS:PV:trust-root-renewal',
            'expires_at' => now()->addYears(2)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('status', 'pending');
        $renewal = RegulatedAccessGrant::query()->where('previous_grant_id', $grant->id)->sole();
        $this->actingAs($approver)->postJson("/regulated/access-grants/{$renewal->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame('superseded', $grant->fresh()->status);
        $this->assertSame($renewal->id, $grant->fresh()->superseded_by_grant_id);

        $this->actingAs($configurer)->postJson("/regulated/access-grants/{$renewal->id}/revoke", [
            'password' => 'Clinical!Password2026',
            'reason' => 'Delegation withdrawn by the sponsor.',
            'evidence_reference' => 'TMF:delegation-withdrawal:2026-42',
        ])->assertOk()->assertJsonPath('status', 'revoked')->assertJsonPath('is_active', false);
        $event = RegulatedAccessGrantEvent::query()->where('event_type', 'revoked')->sole();
        $this->expectQueryFailure(fn () => DB::table('regulated_access_grant_events')
            ->where('id', $event->id)->update(['reason' => 'rewritten evidence']));

        $manifest = ['contract' => 'clinic-study-build.v1', 'study' => ['uuid' => $study->uuid], 'counts' => []];
        $canonical = CanonicalJson::encode($manifest);
        $this->expectQueryFailure(fn () => DB::table('study_build_releases')->insert([
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'regulated_profile_id' => $profile->id,
            'version' => 1, 'protocol_version' => 1, 'status' => 'approved', 'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'manifest_canonical' => $canonical, 'manifest_sha256' => hash('sha256', $canonical),
            'generated_by' => $configurer->id, 'approved_by' => $approver->id, 'approved_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->actingAs($configurer)->postJson("/clinical-extensions/studies/{$study->id}/study-builds")
            ->assertCreated()->assertJsonPath('status', 'draft');
        $build = StudyBuildRelease::query()->sole();
        $this->expectQueryFailure(fn () => DB::table('study_build_releases')->where('id', $build->id)->update([
            'status' => 'approved', 'approved_by' => $configurer->id, 'approved_at' => now(),
        ]));
        $this->actingAs($approver)->postJson("/clinical-extensions/study-builds/{$build->id}/approve", [
            'password' => 'Clinical!Password2026',
        ])->assertOk()->assertJsonPath('status', 'approved');

        [$otherTenant] = $this->domain('other');
        $outsider = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $otherTenant->id, 'name' => 'Outsider',
            'email' => 'outsider-'.Str::random(8).'@example.test', 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::Member, 'status' => 'active',
        ]);
        $this->expectQueryFailure(fn () => DB::table('regulated_access_grants')->insert([
            'study_id' => $study->id, 'user_id' => $outsider->id, 'study_site_id' => null,
            'scope' => RegulatedAccessService::PV_TRANSMIT, 'status' => 'pending', 'is_active' => false,
            'training_evidence_reference' => 'cross-tenant-evidence', 'expires_at' => now()->addYear(),
            'requested_by' => $configurer->id, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    public function test_expiry_is_automatic_and_does_not_leave_access_in_a_renewal_dead_end(): void
    {
        [$tenant, $study] = $this->domain('expiry');
        $configurer = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'expiry-configurer');
        $approver = $this->member($tenant, $study, StudyRole::DataManager, 'expiry-approver');
        $target = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'expiry-target');
        $profile = app(RegulatedProfileService::class)->configure($study, $configurer, 'B', $this->features(ctr_pv: true));
        app(RegulatedProfileService::class)->activate($profile, $approver);

        $baseTime = CarbonImmutable::now('UTC')->startOfSecond();
        CarbonImmutable::setTestNow($baseTime);
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $target, $configurer, [
            'scope' => RegulatedAccessService::PV_CASE,
            'training_evidence_reference' => 'LMS:expiry-boundary',
            'expires_at' => now()->addDay(),
        ]);
        $grant = app(RegulatedProfileService::class)->approveGrant($grant, $approver, 'Clinical!Password2026');
        CarbonImmutable::setTestNow($baseTime->addDays(2));
        $this->assertSame(1, app(RegulatedProfileService::class)->expireDueGrants());
        $this->assertSame('expired', $grant->fresh()->status);
        $renewal = app(RegulatedProfileService::class)->renewGrant($grant->fresh(), $configurer, 'Clinical!Password2026', [
            'reason' => 'Renew after the configured expiry boundary.',
            'training_evidence_reference' => 'LMS:expiry-renewed',
            'expires_at' => now()->addYear(),
        ]);
        $this->assertSame('pending', $renewal->status);
        $this->assertSame($grant->id, $renewal->previous_grant_id);
        CarbonImmutable::setTestNow();
    }

    public function test_imp_only_profile_uses_imp_supply_scope_without_unlocking_rtms_or_treatment_arm(): void
    {
        [$tenant, $study] = $this->domain('imp-only');
        $configurer = $this->member($tenant, $study, StudyRole::SponsorAdmin, 'imp-configurer');
        $approver = $this->member($tenant, $study, StudyRole::DataManager, 'imp-approver');
        $supplyUser = $this->member($tenant, $study, StudyRole::SafetyOfficer, 'imp-supply');
        $profile = app(RegulatedProfileService::class)->configure(
            $study,
            $configurer,
            'B',
            $this->features(ctr_pv: true, imp: true),
        );
        app(RegulatedProfileService::class)->activate($profile, $approver);
        $grant = app(RegulatedProfileService::class)->requestGrant($study, $supplyUser, $configurer, [
            'scope' => RegulatedAccessService::IMP_SUPPLY,
            'training_evidence_reference' => 'LMS:IMP:pharmacy-delegation',
            'expires_at' => now()->addYear(),
        ]);
        app(RegulatedProfileService::class)->approveGrant($grant, $approver, 'Clinical!Password2026');

        $this->assertTrue(app(RegulatedAccessService::class)->allowsScope(
            $supplyUser,
            $study,
            'imp_accountability',
            RegulatedAccessService::IMP_SUPPLY,
        ));
        $this->assertFalse(app(RegulatedAccessService::class)->allowsScope(
            $supplyUser,
            $study,
            'rtms',
            RegulatedAccessService::RTSM_UNBLINDED,
        ));
        $this->actingAs($supplyUser)->postJson("/regulated/studies/{$study->id}/imp-products", [
            'product_code' => 'IMP-ONLY-001', 'blinded_name' => 'Study treatment',
            'treatment_arm' => 'Active 50 mg', 'description' => 'Restricted pharmacy definition',
        ])->assertCreated()->assertJsonMissingPath('treatment_arm')->assertJsonMissingPath('description');
        $this->actingAs($configurer)->postJson("/regulated/studies/{$study->id}/access-grants", [
            'user_id' => $supplyUser->id, 'scope' => RegulatedAccessService::RTSM_UNBLINDED,
            'training_evidence_reference' => 'LMS:RTSM:must-not-be-reachable',
        ])->assertUnprocessable()->assertJsonValidationErrors('regulated_profile');
    }

    private function domain(string $suffix): array
    {
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => "Trust {$suffix}",
            'slug' => 'trust-'.$suffix.'-'.Str::lower(Str::random(6)), 'status' => 'active',
        ]);
        $owner = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Owner',
            'email' => "owner-{$suffix}-".Str::random(6).'@example.test',
            'password' => Hash::make('Clinical!Password2026'), 'tenant_role' => TenantRole::TenantAdmin,
            'status' => 'active', 'email_verified_at' => now(),
        ]);
        $study = Study::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id,
            'code' => 'TRUST-'.Str::upper(Str::random(6)), 'protocol_number' => 'P-'.Str::upper(Str::random(8)),
            'title' => "Trust roots {$suffix}", 'sponsor_name' => 'Sponsor', 'status' => 'draft',
            'protocol_version' => 1, 'created_by' => $owner->id,
        ]);

        return [$tenant, $study];
    }

    private function member(Tenant $tenant, Study $study, StudyRole $role, string $suffix): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $suffix,
            'email' => $suffix.'-'.Str::random(6).'@example.test',
            'password' => Hash::make('Clinical!Password2026'), 'tenant_role' => TenantRole::Member,
            'status' => 'active', 'email_verified_at' => now(),
        ]);
        StudyMembership::query()->create([
            'study_id' => $study->id, 'user_id' => $user->id, 'study_site_id' => null,
            'role' => $role, 'is_active' => true, 'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(), 'last_access_reviewed_at' => now(),
            'access_review_due_at' => now()->addMonths(6),
        ]);

        return $user;
    }

    private function features(bool $ctr_pv = false, bool $e2b = false, bool $rtms = false, bool $imp = false): array
    {
        return [
            'ctr_pv' => $ctr_pv, 'e2b_r3' => $e2b, 'rtms' => $rtms,
            'imp_accountability' => $imp, 'mdr' => false, 'ivdr' => false,
        ];
    }

    private function expectQueryFailure(callable $operation): void
    {
        try {
            DB::transaction(fn () => $operation());
            $this->fail('Expected database trust-root rejection.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }
}
