<?php

namespace Tests\Feature;

use App\Enums\StudyRole;
use App\Enums\TenantRole;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditTrailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_scoped_monitor_sees_only_site_aggregates_and_not_study_wide_audit(): void
    {
        $tenant = $this->tenant();
        $study = $this->study($tenant);
        $siteA = $this->site($study, 'A01');
        $siteB = $this->site($study, 'B01');
        $monitor = $this->user($tenant, TenantRole::Member, 'monitor-scope@example.test');
        StudyMembership::query()->create([
            'study_id' => $study->id,
            'user_id' => $monitor->id,
            'study_site_id' => $siteA->id,
            'role' => StudyRole::Monitor,
            'is_active' => true,
            'training_confirmed_at' => now(),
        ]);
        $this->subject($study, $siteA, 'A01-0001');
        $this->subject($study, $siteB, 'B01-0001');
        app(AuditTrailService::class)->record(
            $tenant,
            $study,
            null,
            'scope.test',
            '2',
            ['sensitive' => 'site-b'],
        );

        $this->actingAs($monitor)->get("/studies/{$study->id}")
            ->assertOk()
            ->assertViewHas('study', fn (Study $visible): bool => $visible->subjects_count === 1
                && $visible->subjects->pluck('study_site_id')->all() === [$siteA->id]);
        $this->actingAs($monitor)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['subjects'] === 1)
            ->assertViewHas('studies', fn ($studies): bool => $studies->sole()->subjects_count === 1
                && $studies->sole()->sites_count === 1);
        $this->actingAs($monitor)->getJson("/studies/{$study->id}/audit-trail?include_payload=1")
            ->assertForbidden();
    }

    public function test_tenant_admin_cannot_perform_clinical_action_without_study_delegation(): void
    {
        $tenant = $this->tenant();
        $study = $this->study($tenant);
        $site = $this->site($study, 'A01');
        $subject = $this->subject($study, $site, 'A01-0001');
        $admin = $this->user($tenant, TenantRole::TenantAdmin, 'admin-no-delegation@example.test');

        $this->actingAs($admin)->post("/subjects/{$subject->id}/consents", [
            'consent_type' => 'main_icf',
            'document_version' => '1.0',
            'document_sha256' => str_repeat('a', 64),
            'status' => 'given',
            'method' => 'paper',
            'decision_at' => now()->subMinute()->toIso8601String(),
            'effective_at' => now()->subMinute()->toIso8601String(),
        ])->assertForbidden();
    }

    public function test_deactivated_account_is_rejected_on_the_next_authenticated_request(): void
    {
        $tenant = $this->tenant();
        $user = $this->user($tenant, TenantRole::TenantAdmin, 'inactive@example.test');
        $this->actingAs($user);
        $user->update(['status' => 'inactive']);

        $this->getJson('/dashboard')->assertUnauthorized();
        $this->assertGuest();
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Security Tenant',
            'slug' => 'security-'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
    }

    private function study(Tenant $tenant): Study
    {
        return Study::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'code' => 'SEC-'.Str::upper(Str::random(5)),
            'protocol_number' => 'PROT-'.Str::upper(Str::random(8)),
            'title' => 'Security boundary study',
            'sponsor_name' => 'Security Sponsor',
            'status' => 'active',
        ]);
    }

    private function site(Study $study, string $code): StudySite
    {
        return StudySite::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'code' => $code,
            'name' => $code,
            'country_code' => 'PL',
            'status' => 'active',
            'timezone' => 'Europe/Warsaw',
        ]);
    }

    private function subject(Study $study, StudySite $site, string $key): Subject
    {
        return Subject::query()->create([
            'uuid' => (string) Str::uuid(),
            'study_id' => $study->id,
            'study_site_id' => $site->id,
            'subject_key' => $key,
            'status' => 'screened',
            'screened_at' => now(),
        ]);
    }

    private function user(Tenant $tenant, TenantRole $role, string $email): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => $role,
            'status' => 'active',
        ]);
    }
}
