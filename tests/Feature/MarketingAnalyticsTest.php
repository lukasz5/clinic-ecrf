<?php

namespace Tests\Feature;

use Tests\TestCase;

class MarketingAnalyticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['clinic.public_marketing_only' => true]);
    }

    public function test_clinic_landing_renders_only_its_stream_and_consent_gate(): void
    {
        config([
            'marketing.google_analytics.host' => 'clinic.strefaankiet.pl',
            'marketing.google_analytics.measurement_id' => 'G-ERMBKJ1CH8',
        ]);

        $this->get('https://clinic.strefaankiet.pl/')
            ->assertOk()
            ->assertSee('name="marketing-analytics"', false)
            ->assertSee('content="G-ERMBKJ1CH8"', false)
            ->assertSee('data-host="clinic.strefaankiet.pl"', false)
            ->assertSee('data-analytics-consent', false)
            ->assertSee('data-analytics-consent-accept', false)
            ->assertSee('data-analytics-consent-reject', false)
            ->assertDontSee('G-F04WHT3KS0', false);
    }

    public function test_clinic_stream_fails_closed_on_wrong_host_and_non_landing_pages(): void
    {
        config([
            'marketing.google_analytics.host' => 'clinic.strefaankiet.pl',
            'marketing.google_analytics.measurement_id' => 'G-ERMBKJ1CH8',
        ]);

        $this->get('https://strefaankiet.pl/')
            ->assertOk()
            ->assertDontSee('name="marketing-analytics"', false)
            ->assertDontSee('G-ERMBKJ1CH8', false);

        foreach (['/kontakt', '/login'] as $path) {
            $this->get('https://clinic.strefaankiet.pl'.$path)
                ->assertOk()
                ->assertDontSee('name="marketing-analytics"', false)
                ->assertDontSee('G-ERMBKJ1CH8', false);
        }

        $this->get('https://clinic.strefaankiet.pl/legal/privacy')
            ->assertOk()
            ->assertDontSee('name="marketing-analytics"', false);
    }

    public function test_production_csp_allows_google_only_on_the_approved_landing(): void
    {
        $this->app['env'] = 'production';
        config([
            'marketing.google_analytics.host' => 'clinic.strefaankiet.pl',
            'marketing.google_analytics.measurement_id' => 'G-ERMBKJ1CH8',
        ]);

        $landingPolicy = (string) $this->get('https://clinic.strefaankiet.pl/')
            ->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('https://www.googletagmanager.com', $landingPolicy);
        $this->assertStringContainsString('https://www.google-analytics.com', $landingPolicy);
        $this->assertStringContainsString('https://region1.google-analytics.com', $landingPolicy);

        $loginPolicy = (string) $this->get('https://clinic.strefaankiet.pl/login')
            ->headers->get('Content-Security-Policy');

        $this->assertStringNotContainsString('googletagmanager.com', $loginPolicy);
        $this->assertStringNotContainsString('google-analytics.com', $loginPolicy);
    }
}
