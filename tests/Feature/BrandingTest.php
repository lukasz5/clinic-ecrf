<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Study;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\LoginMfaCodeNotification;
use App\Notifications\PasswordResetNotification;
use App\Notifications\UserInvitationNotification;
use App\Support\Branding;
use App\Support\BrandPalette;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsAccessibleMarkup;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use AssertsAccessibleMarkup;
    use RefreshDatabase;

    private const CUSTOM = [
        'branding.name' => 'Badania & Rozwój "Omega"',
        'branding.organization' => 'Klinika Omega <Kraków>',
        'branding.logo' => 'favicon-512.png',
        'branding.favicon' => '/apple-touch-icon.png',
        'branding.primary_color' => '#7A1FA2',
        'branding.support_email' => 'pomoc@omega.example',
        'branding.powered_by' => 'Oparte na Clinic eCRF',
    ];

    public function test_an_installation_that_sets_nothing_keeps_the_present_brand(): void
    {
        config(['branding' => $this->configurationFromEnvironment([])]);
        $brand = app(Branding::class);

        $this->assertSame([], $brand->rejected());
        $this->assertSame('', $brand->styles());
        $this->get('/login')->assertOk()
            ->assertSee('<title>Logowanie · Clinic eCRF</title>', false)
            ->assertSee('StrefaBadań · dane kliniczne')
            ->assertSee('images/brand/strefabadan-mark.svg')
            ->assertSee('favicon.ico')
            ->assertDontSee('--brand-primary:', false)
            ->assertDontSee('Pomoc:');
        $this->actingAs($this->admin())->get('/dashboard')->assertOk()->assertSee('<title>Pulpit · StrefaBadań</title>', false);
        $this->assertSame('Kod logowania Clinic eCRF', (new LoginMfaCodeNotification('000000'))->toMail(new User)->subject);
    }

    public function test_configured_brand_replaces_the_vendor_on_every_screen(): void
    {
        config(self::CUSTOM);
        $admin = $this->admin();
        $pages = [
            $this->get('/login')->assertOk()->getContent(),
            $this->get('/forgot-password')->assertOk()->getContent(),
        ];
        $this->actingAs($admin)->from('/administration/users')->post('/tenant/invitations', ['name' => 'Osoba Testowa', 'email' => 'osoba@example.test']);
        $invitation = parse_url((string) session('invitation_url'), PHP_URL_PATH);
        $this->actingAs($admin)->post('/studies', ['code' => 'DEMO-1', 'protocol_number' => 'P-1', 'title' => 'Badanie', 'sponsor_name' => 'Sponsor']);
        foreach (['/dashboard', '/studies', '/studies/'.Study::query()->sole()->id] as $page) {
            $pages[] = $this->actingAs($admin)->get($page)->assertOk()->getContent();
        }
        $this->post('/logout');
        foreach ($pages as $html) {
            $this->assertStringContainsString('Klinika Omega &lt;Kraków&gt;', $html);
        }
        // The invitation names the inviting organisation instead of the brand line.
        $pages[] = $this->get($invitation)->assertOk()->getContent();

        foreach ($pages as $html) {
            $this->assertAccessiblePage($html);
            $this->assertStringNotContainsString('<Kraków>', $html);
            $this->assertStringContainsString('--brand-primary:#7a1fa2;', $html);
            $this->assertStringContainsString('mailto:pomoc@omega.example', $html);
            $this->assertStringContainsString('Oparte na Clinic eCRF', $html);
            $this->assertStringContainsString('apple-touch-icon.png?v=', $html);
            foreach (['StrefaBadań', 'strefabadan-mark', 'favicon.ico', 'StrefaAnkiet'] as $vendor) {
                $this->assertStringNotContainsString($vendor, $html);
            }
            $this->assertStringNotContainsString('Clinic eCRF', str_replace('Oparte na Clinic eCRF', '', $html));
        }
        $this->assertStringContainsString('<title>Logowanie · Badania &amp; Rozwój &quot;Omega&quot;</title>', $pages[0]);
    }

    public function test_emails_carry_the_configured_brand(): void
    {
        config([...self::CUSTOM, 'branding.name' => 'Omega eCRF', 'app.name' => 'Clinic StrefaAnkiet']);
        Notification::fake();
        $user = $this->admin();
        $this->post('/forgot-password', ['email' => $user->email]);
        Notification::assertSentTo($user, PasswordResetNotification::class);

        $messages = [
            'Zmiana hasła w Omega eCRF' => new PasswordResetNotification('synthetic-token'),
            'Zaproszenie do Omega eCRF' => new UserInvitationNotification('http://localhost/invitations/x', 'Klinika', '2026-01-01'),
            'Kod logowania Omega eCRF' => new LoginMfaCodeNotification('000000'),
        ];
        foreach ($messages as $subject => $notification) {
            $mail = $notification->toMail($user);
            $html = (string) $mail->render();
            $this->assertSame($subject, $mail->subject);
            $this->assertStringContainsString('Omega eCRF', $html);
            $this->assertStringContainsString('pomoc@omega.example', $html);
            $this->assertStringContainsString('Pozdrawiamy,<br', $html);
            $this->assertStringNotContainsString('StrefaAnkiet', $html);
            $this->assertStringNotContainsString('Clinic eCRF', $html);
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidValues(): iterable
    {
        yield 'empty name' => ['name', '  '];
        yield 'name with a line break' => ['name', "Omega\r\nBcc: x@example.test"];
        yield 'overlong name' => ['name', str_repeat('a', 61)];
        yield 'named colour' => ['primary_color', 'red'];
        yield 'css injection' => ['primary_color', '#123456;}body{display:none'];
        yield 'colour with a trailing line' => ['primary_color', "#123456\n}"];
        yield 'remote logo' => ['logo', 'https://example.test/logo.svg'];
        yield 'protocol-relative logo' => ['logo', '//example.test/logo.svg'];
        yield 'data logo' => ['logo', 'data:image/svg+xml;base64,PHN2Zz4=.svg'];
        yield 'path traversal' => ['logo', 'images/../../.env.svg'];
        yield 'not an image' => ['logo', 'index.php'];
        yield 'missing file' => ['logo', 'images/brand/missing.svg'];
        yield 'remote favicon' => ['favicon', 'http://example.test/favicon.ico'];
        yield 'invalid support address' => ['support_email', 'javascript:alert(1)'];
        yield 'array' => ['organization', ['a']];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_values_fall_back_to_the_default(string $key, mixed $value): void
    {
        config(["branding.{$key}" => $value]);
        $brand = app(Branding::class);

        $this->assertSame(config("branding.defaults.{$key}"), $brand->value($key));
        $this->assertSame([$key], $brand->rejected());
        $this->get('/login')->assertOk()->assertDontSee('example.test')->assertDontSee('display:none', false);
        $this->artisan('clinic:branding')->expectsOutputToContain('wartość odrzucona')->assertFailed();
    }

    public function test_an_empty_organisation_hides_the_line(): void
    {
        config(['branding.name' => 'Omega eCRF', 'branding.organization' => '']);

        $this->get('/login')->assertOk()->assertDontSee('StrefaBadań');
        $this->get('/forgot-password')->assertSee('<title>Reset hasła · Omega eCRF</title>', false);
    }

    public function test_text_stays_readable_on_any_primary_colour(): void
    {
        foreach ([0, 51, 102, 128, 153, 204, 255] as $red) {
            foreach ([0, 51, 102, 128, 153, 204, 255] as $green) {
                foreach ([0, 102, 153, 255] as $blue) {
                    $colour = sprintf('#%02x%02x%02x', $red, $green, $blue);
                    $shades = BrandPalette::from($colour);
                    $pairs = [
                        [$shades['--brand-on-primary'], $colour],
                        [$shades['--brand-on-primary'], $shades['--brand-primary-hover']],
                        [$shades['--color-clinic-600'], '#ffffff'],
                        [$shades['--color-clinic-700'], $shades['--color-clinic-50']],
                        ['#ffffff', $shades['--brand-panel-start']],
                    ];
                    foreach ($pairs as [$text, $background]) {
                        $this->assertGreaterThanOrEqual(4.5, BrandPalette::contrast($text, $background), "{$colour}: {$text} na {$background}");
                    }
                }
            }
        }
    }

    public function test_environment_variables_reach_the_configuration(): void
    {
        $configuration = $this->configurationFromEnvironment([
            'CLINIC_BRAND_NAME' => 'Omega eCRF', 'CLINIC_BRAND_ORGANIZATION' => '', 'CLINIC_BRAND_LOGO' => 'favicon-512.png',
            'CLINIC_BRAND_FAVICON' => 'favicon.ico', 'CLINIC_BRAND_PRIMARY_COLOR' => '#123', 'CLINIC_BRAND_SUPPORT_EMAIL' => 'pomoc@omega.example',
            'CLINIC_BRAND_POWERED_BY' => 'Oparte na Clinic eCRF',
        ]);
        config(['branding' => $configuration]);
        $brand = app(Branding::class);

        $this->assertSame([], $brand->rejected());
        $this->assertSame(['Omega eCRF', '', '#112233', 'image/x-icon'], [$brand->name(), $brand->organization(), $brand->value('primary_color'), $brand->faviconType()]);
        foreach (['.env.example', '.env.production.example', 'docker-compose.production.yml', 'docs/WHITE_LABEL.md'] as $file) {
            foreach (['NAME', 'ORGANIZATION', 'LOGO', 'FAVICON', 'PRIMARY_COLOR', 'SUPPORT_EMAIL', 'POWERED_BY'] as $variable) {
                $this->assertStringContainsString('CLINIC_BRAND_'.$variable, (string) file_get_contents(base_path($file)), $file);
            }
        }
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private function configurationFromEnvironment(array $values): array
    {
        $before = array_filter($_ENV, fn (string $key): bool => str_starts_with($key, 'CLINIC_BRAND_'), ARRAY_FILTER_USE_KEY);
        $set = static function (array $variables, bool $remove): void {
            foreach ($variables as $key => $value) {
                putenv($remove ? $key : "{$key}={$value}");
                if ($remove) {
                    unset($_ENV[$key], $_SERVER[$key]);
                } else {
                    $_ENV[$key] = $_SERVER[$key] = $value;
                }
            }
        };
        $set($before, true);
        $set($values, false);
        try {
            return require config_path('branding.php');
        } finally {
            $set($values, true);
            $set($before, false);
        }
    }

    private function admin(): User
    {
        return User::factory()->for(Tenant::factory())->create(['tenant_role' => TenantRole::TenantAdmin, 'status' => 'active']);
    }
}
