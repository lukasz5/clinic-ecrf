<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationShellLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_screens_do_not_lead_to_the_vendor_marketing_pages(): void
    {
        foreach (['/login', '/forgot-password', '/reset-password/synthetic-token'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            preg_match_all('/<a\b[^>]*href="([^"]*)"/', $html, $links);

            foreach (['landing', 'tutorials', 'contact'] as $route) {
                $this->assertNotContains(route($route), $links[1], "{$path} prowadzi do strony marketingowej {$route}.");
            }
        }

        $this->get('/forgot-password')->assertSee('href="'.route('login').'" class="flex items-center gap-3"', false);
    }
}
