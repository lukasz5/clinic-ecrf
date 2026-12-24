<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\ImpAccountabilityEntry;
use App\Models\RegulatedSafetyCase;
use App\Models\RegulatedSafetyCaseVersion;
use App\Models\RtmsKit;
use App\Models\RtmsRandomization;
use App\Models\SafetyEvent;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\CanonicalJson;
use App\Services\Regulated\RegulatedAccessService;
use App\Services\Regulated\RegulatedProfileService;
use App\Support\RegulatedOperationsCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RegulatedOperationsWorklistTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Clinical!Password2026';

    public function test_every_allowlisted_projection_compiles_against_the_current_schema(): void
    {
        foreach (RegulatedOperationsCatalog::resources() as $key => $specification) {
            $query = DB::table($specification['table']);
            foreach ($specification['joins'] as [$type, $table, $first, $operator, $second]) {
                $type === 'left_join'
                    ? $query->leftJoin($table, $first, $operator, $second)
                    : $query->join($table, $first, $operator, $second);
            }
            $query->where($specification['studyColumn'], -1);
            foreach ($specification['where'] as $where) {
                $where[0] === 'not_null'
                    ? $query->whereNotNull($where[1])
                    : $query->where($where[1], $where[0], $where[2]);
            }
            $select = ['item.id as id', 'item.uuid as uuid'];
            foreach ([...$specification['columns'], ...$specification['metadata']] as $alias => $expression) {
                $select[] = str_starts_with($expression, '@')
                    ? DB::raw(substr($expression, 1).' as projection_'.$alias)
                    : $expression.' as projection_'.$alias;
            }

            $this->assertSame([], $query->select($select)->orderByDesc($specification['order'])->limit(1)->get()->all(), $key);
        }
    }

    public function test_authorized_resource_api_is_paginated_and_site_scoped(): void
    {
        $domain = $this->domain();
        $visible = $this->safetyVersion($domain['study'], $domain['siteA'], $domain['actor'], 'PV-SITE-A');
        $hidden = $this->safetyVersion($domain['study'], $domain['siteB'], $domain['actor'], 'PV-SITE-B');

        $response = $this->actingAs($domain['actor'])->getJson(
            "/regulated-operations/studies/{$domain['study']->id}/resources/b-safety-versions?per_page=1",
        );

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('resource.key', 'b-safety-versions')
            ->assertJsonPath('records.per_page', 1)
            ->assertJsonPath('records.total', 1)
            ->assertJsonPath('records.data.0.uuid', $visible->uuid)
            ->assertJsonPath('records.data.0.site.code', 'PL01')
            ->assertJsonPath('records.data.0.hash', $visible->payload_sha256)
            ->assertJsonCount(1, 'records.data.0.actions')
            ->assertJsonPath('records.data.0.actions.0.label', 'Dodaj ocenę')
            ->assertJsonMissing(['uuid' => $hidden->uuid])
            ->assertJsonMissingPath('records.data.0.canonical_payload');

        $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-safety-versions/{$visible->uuid}")
            ->assertOk()
            ->assertJsonPath('record.uuid', $visible->uuid);
        $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-safety-versions/{$hidden->uuid}")
            ->assertNotFound();
    }

    public function test_cross_tenant_study_is_not_discoverable(): void
    {
        $domain = $this->domain();
        $otherTenant = $this->tenant('other-sponsor');
        $otherOwner = $this->user($otherTenant, 'other-owner@example.test', TenantRole::TenantAdmin);
        $otherStudy = $this->study($otherTenant, $otherOwner, 'OTHER-01');

        $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$otherStudy->id}/worklist")
            ->assertNotFound();
    }

    public function test_blinded_user_sees_only_safe_rtms_metadata_and_cannot_open_schedule_resources(): void
    {
        $domain = $this->domain();
        $kit = RtmsKit::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $domain['study']->id,
            'study_site_id' => $domain['siteA']->id,
            'kit_code' => 'KIT-SECRET-001',
            'blinded_label' => 'KIT A001',
            'treatment_arm' => 'TOP-SECRET-ACTIVE-ARM',
            'lot_number' => 'LOT-001',
            'expires_at' => now()->addYear(),
            'status' => 'available',
        ]);
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $domain['study']->id,
            'study_site_id' => $domain['siteA']->id,
            'subject_key' => 'PL01-RTMS-001',
            'status' => 'active',
            'screened_at' => now()->subDay(),
            'enrolled_at' => now()->subDay(),
            'created_by' => $domain['actor']->id,
        ]);
        RtmsRandomization::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $domain['study']->id,
            'subject_id' => $subject->id,
            'study_site_id' => $domain['siteA']->id,
            'kit_id' => $kit->id,
            'randomization_number' => 'RND-SAFE-001',
            'stratification' => ['age_band' => 'secret-stratum'],
            'treatment_arm' => 'TOP-SECRET-ACTIVE-ARM',
            'allocation_method' => 'fefo_dispensing_not_randomization',
            'status' => 'dispensed',
            'randomized_at' => now(),
            'randomized_by' => $domain['actor']->id,
        ]);
        ImpAccountabilityEntry::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $domain['study']->id,
            'study_site_id' => $domain['siteA']->id,
            'kit_id' => $kit->id,
            'sequence' => 1,
            'action' => 'received',
            'quantity' => 1,
            'balance_after' => 1,
            'reason' => 'TOP-SECRET-KIT-REASON',
            'recorded_by' => $domain['actor']->id,
            'previous_event_sha256' => null,
            'event_sha256' => hash('sha256', 'safe-accountability-event'),
            'recorded_at' => now(),
        ]);

        $catalog = $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/worklist")
            ->assertOk();
        $resourceKeys = collect($catalog->json('resources'))->pluck('key');
        $this->assertTrue($resourceKeys->contains('b-rtms-kits'));
        $this->assertTrue($resourceKeys->contains('b-rtms-randomizations'));
        $this->assertTrue($resourceKeys->contains('b-imp-accountability'));
        $this->assertFalse($resourceKeys->contains('b-rtms-schedules'));
        $this->assertFalse($resourceKeys->contains('b-rtms-schedule-slots'));

        $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-rtms-schedules")
            ->assertForbidden();
        $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-rtms-schedule-slots")
            ->assertForbidden();

        $safe = $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-rtms-kits")
            ->assertOk()
            ->assertJsonPath('records.data.0.reference', 'KIT A001')
            ->assertJsonMissingPath('records.data.0.treatment_arm')
            ->assertJsonMissingPath('records.data.0.metadata.treatment_arm');
        $this->assertStringNotContainsString('TOP-SECRET-ACTIVE-ARM', $safe->getContent());
        $this->assertStringNotContainsString('allocation_code', $safe->getContent());
        $this->assertStringNotContainsString('detached_signature', $safe->getContent());

        $randomizations = $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-rtms-randomizations")
            ->assertOk()
            ->assertJsonPath('records.data.0.reference', 'RND-SAFE-001')
            ->assertJsonPath('records.data.0.status', 'dispensed');
        foreach (['TOP-SECRET-ACTIVE-ARM', 'secret-stratum', 'treatment_arm', 'stratification', 'allocation_method', 'rtms_schedule_id', 'rtms_schedule_slot_id', 'allocation_code'] as $secret) {
            $this->assertStringNotContainsString($secret, $randomizations->getContent());
        }

        $accountability = $this->actingAs($domain['actor'])
            ->getJson("/regulated-operations/studies/{$domain['study']->id}/resources/b-imp-accountability")
            ->assertOk()
            ->assertJsonPath('records.data.0.status', 'received')
            ->assertJsonPath('records.data.0.metadata.sequence', 1)
            ->assertJsonPath('records.data.0.metadata.quantity', 1)
            ->assertJsonPath('records.data.0.metadata.balance_after', 1)
            ->assertJsonPath('records.data.0.hash', hash('sha256', 'safe-accountability-event'));
        foreach (['TOP-SECRET-KIT-REASON', 'reason', 'kit_id', 'subject_id', 'treatment_arm'] as $secret) {
            $this->assertStringNotContainsString($secret, $accountability->getContent());
        }

        $catalogSpecifications = RegulatedOperationsCatalog::resources();
        $randomizationProjection = json_encode($catalogSpecifications['b-rtms-randomizations'], JSON_THROW_ON_ERROR);
        $accountabilityProjection = json_encode($catalogSpecifications['b-imp-accountability'], JSON_THROW_ON_ERROR);
        foreach (['treatment_arm', 'stratification', 'allocation_method', 'rtms_schedule_id', 'rtms_schedule_slot_id', 'allocation_code'] as $forbiddenColumn) {
            $this->assertStringNotContainsString($forbiddenColumn, $randomizationProjection);
        }
        foreach (['reason', 'kit_id', 'subject_id', 'witness_evidence_sha256'] as $forbiddenColumn) {
            $this->assertStringNotContainsString($forbiddenColumn, $accountabilityProjection);
        }

        $this->actingAs($domain['actor'])
            ->get("/regulated-operations/studies/{$domain['study']->id}?resource=b-rtms-kits")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('KIT A001')
            ->assertDontSee('TOP-SECRET-ACTIVE-ARM');
    }

    /** @return array<string, mixed> */
    private function domain(): array
    {
        $tenant = $this->tenant('worklist-sponsor');
        $configurer = $this->user($tenant, 'configurer@example.test', TenantRole::TenantAdmin);
        $approver = $this->user($tenant, 'approver@example.test', TenantRole::TenantAdmin);
        $actor = $this->user($tenant, 'investigator@example.test', TenantRole::Member);
        $study = $this->study($tenant, $configurer, 'WORKLIST-01');
        $siteA = $this->site($study, 'PL01');
        $siteB = $this->site($study, 'PL02');

        $this->membership($study, $configurer, StudyRole::SponsorAdmin);
        $this->membership($study, $approver, StudyRole::SponsorAdmin);
        $this->membership($study, $actor, StudyRole::Investigator, $siteA);

        $profiles = app(RegulatedProfileService::class);
        $profile = $profiles->configure($study, $configurer, 'B', [
            'ctr_pv' => true,
            'e2b_r3' => false,
            'rtms' => true,
            'imp_accountability' => true,
            'mdr' => false,
            'ivdr' => false,
        ]);
        $profiles->activate($profile, $approver);
        foreach ([RegulatedAccessService::PV_CASE, RegulatedAccessService::RTSM_BLINDED, RegulatedAccessService::IMP_SUPPLY] as $scope) {
            $grant = $profiles->requestGrant($study, $actor, $configurer, [
                'study_site_id' => $siteA->id,
                'scope' => $scope,
                'training_evidence_reference' => 'LMS:worklist:'.$scope,
                'expires_at' => now()->addYear(),
            ]);
            $profiles->approveGrant($grant, $approver, self::PASSWORD);
        }

        return compact('tenant', 'configurer', 'approver', 'actor', 'study', 'siteA', 'siteB');
    }

    private function safetyVersion(Study $study, StudySite $site, User $actor, string $caseNumber): RegulatedSafetyCaseVersion
    {
        $subject = Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => $site->code.'-'.$caseNumber,
            'status' => 'active',
            'screened_at' => now()->subDay(),
            'enrolled_at' => now()->subDay(),
            'created_by' => $actor->id,
        ]);
        $event = SafetyEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'subject_id' => $subject->id,
            'event_number' => 'AE-'.$caseNumber,
            'type' => 'sae',
            'term' => 'Hospitalisation',
            'narrative' => 'Encrypted clinical narrative for worklist isolation testing.',
            'severity' => 'severe',
            'serious' => true,
            'seriousness_criteria' => ['hospitalization'],
            'causality' => 'possible',
            'expectedness' => 'unexpected',
            'outcome' => 'not_recovered',
            'onset_at' => now()->subDay(),
            'reported_at' => now()->subHours(2),
            'status' => 'open',
            'reported_by' => $actor->id,
        ]);
        $snapshot = ['case_number' => $caseNumber, 'source' => 'test'];
        $case = RegulatedSafetyCase::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'safety_event_id' => $event->id,
            'subject_id' => $subject->id,
            'case_number' => $caseNumber,
            'classification' => 'sae',
            'causality' => 'possible',
            'expectedness' => 'unexpected',
            'outcome' => 'not_recovered',
            'seriousness_criteria' => ['hospitalization'],
            'sponsor_awareness_at' => now()->subHours(2),
            'initial_due_at' => now()->addDays(7),
            'deadline_policy_version' => 'test-policy-v1',
            'status' => 'open',
            'version' => 1,
            'initial_snapshot' => $snapshot,
            'payload_sha256' => hash('sha256', CanonicalJson::encode($snapshot)),
            'created_by' => $actor->id,
        ]);
        $payload = ['case_uuid' => $case->uuid, 'version' => 1, 'narrative' => 'encrypted payload'];

        return RegulatedSafetyCaseVersion::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'safety_case_id' => $case->id,
            'version' => 1,
            'version_type' => 'initial',
            'schema_version' => 'clinic-safety.v2',
            'canonical_payload' => $payload,
            'payload_sha256' => hash('sha256', CanonicalJson::encode($payload)),
            'created_by' => $actor->id,
            'recorded_at' => now(),
        ]);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => Str::headline($slug),
            'slug' => $slug.'-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
    }

    private function user(Tenant $tenant, string $email, TenantRole $role): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => Str::before($email, '@'),
            'email' => Str::lower(Str::random(5)).'-'.$email,
            'password' => Hash::make(self::PASSWORD),
            'tenant_role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    private function study(Tenant $tenant, User $creator, string $code): Study
    {
        return Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => $code.'-'.Str::upper(Str::random(4)),
            'protocol_number' => 'P-'.Str::upper(Str::random(8)),
            'title' => 'Regulated operational worklist test',
            'sponsor_name' => $tenant->name,
            'protocol_version' => 1,
            'status' => 'active',
            'released_at' => now(),
            'created_by' => $creator->id,
        ]);
    }

    private function site(Study $study, string $code): StudySite
    {
        return StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => $code,
            'name' => 'Site '.$code,
            'country_code' => 'PL',
            'timezone' => 'Europe/Warsaw',
            'status' => 'active',
            'activated_at' => now(),
        ]);
    }

    private function membership(Study $study, User $user, StudyRole $role, ?StudySite $site = null): void
    {
        StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $user->id,
            'study_site_id' => $site?->id,
            'role' => $role,
            'is_active' => true,
            'training_confirmed_at' => now(),
            'training_expires_at' => now()->addYear(),
            'access_review_due_at' => now()->addYear(),
        ]);
    }
}
