<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

class PolishInterfaceMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_framework_message_has_a_polish_counterpart(): void
    {
        foreach (['auth', 'pagination', 'passwords', 'validation'] as $file) {
            $english = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            $polish = require lang_path("pl/{$file}.php");

            foreach (Arr::dot(Arr::except($english, ['custom', 'attributes'])) as $key => $message) {
                $this->assertNotSame('', (string) Arr::get($polish, $key), "Brak tłumaczenia {$file}.{$key}.");
                $this->assertNotSame($message, Arr::get($polish, $key), "Tłumaczenie {$file}.{$key} jest nadal angielskie.");
                preg_match_all('/:[a-z]+/', $message, $expected);
                preg_match_all('/:[a-z]+/', (string) Arr::get($polish, $key), $actual);
                $this->assertSame([], array_diff($actual[0], $expected[0]), "Tłumaczenie {$file}.{$key} używa nieznanego symbolu.");
            }
        }
    }

    public function test_form_errors_name_the_field_in_polish(): void
    {
        $admin = User::factory()->for(Tenant::factory())->create(['tenant_role' => TenantRole::TenantAdmin]);

        $this->post('/login', ['email' => 'to-nie-adres', 'password' => 'x'])
            ->assertSessionHasErrors(['email' => 'Pole „adres e-mail” musi zawierać prawidłowy adres e-mail.']);
        $this->actingAs($admin)->post('/studies', [
            'code' => 'DEMO 1', 'title' => 'Badanie', 'sponsor_name' => 'Sponsor',
        ])->assertSessionHasErrors([
            'code' => 'Pole „kod” może zawierać tylko litery, cyfry, myślniki i podkreślenia, bez spacji.',
            'protocol_number' => 'Pole „numer protokołu” jest wymagane.',
        ]);
    }

    public function test_password_reset_email_is_in_polish(): void
    {
        $user = User::factory()->for(Tenant::factory())->create();
        $html = (string) (new ResetPassword('synthetic-token'))->toMail($user)->render();

        $this->assertStringContainsString('Ustaw nowe hasło', $html);
        $this->assertStringContainsString('Link do zmiany hasła wygaśnie za 60 min.', $html);
        foreach (['Hello!', 'Regards', 'password reset', 'having trouble', 'All rights reserved'] as $english) {
            $this->assertStringNotContainsString($english, $html);
        }
    }
}
