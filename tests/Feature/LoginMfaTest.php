<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\LoginMfaChallenge;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\LoginMfaCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoginMfaTest extends TestCase
{
    use RefreshDatabase;

    public function test_required_email_mfa_blocks_session_until_the_one_time_code_is_verified(): void
    {
        config()->set('clinic.auth.mfa_required', true);
        Notification::fake();
        $tenant = Tenant::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => 'MFA Tenant', 'slug' => 'mfa-tenant', 'status' => 'active',
        ]);
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'MFA User',
            'email' => 'mfa@example.test', 'password' => Hash::make('Clinical!Password2026'),
            'tenant_role' => TenantRole::TenantAdmin, 'status' => 'active', 'email_verified_at' => now(),
        ]);

        $this->post('/login', ['email' => $user->email, 'password' => 'Clinical!Password2026'])
            ->assertRedirect(route('mfa.challenge'));
        $this->assertGuest();
        $notification = Notification::sent($user, LoginMfaCodeNotification::class)->sole();

        $this->post('/mfa/challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertSame(1, LoginMfaChallenge::query()->sole()->attempts);
        $this->post('/mfa/challenge', ['code' => $notification->code])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertNotNull(LoginMfaChallenge::query()->sole()->consumed_at);
    }
}
