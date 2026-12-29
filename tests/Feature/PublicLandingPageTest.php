<?php

namespace Tests\Feature;

use App\Services\Marketing\Blog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicLandingPageTest extends TestCase
{
    private const MARKETING_PAGES = [
        '/',
        '/white-label',
        '/ecrf-co-to-jest',
        '/ile-kosztuje-ecrf',
        '/porownanie-systemow-ecrf',
        '/samouczki',
        '/kontakt',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'clinic.public_marketing_only' => true,
            'marketing.open_source.repository_url' => '',
        ]);
    }

    public function test_every_public_landing_link_has_an_expected_target(): void
    {
        $actual = $this->links($this->get('/')->assertOk()->getContent());
        $home = url('/').'/';
        $expected = [
            '#start',
            '#instalacja',
            $home,
            $home.'#funkcje',
            $home.'#instalacja',
            route('white-label'),
            route('white-label').'#wycena',
            route('ecrf-guide'),
            route('ecrf-pricing'),
            route('ecrf-comparison'),
            route('tutorials'),
            route('contact'),
            config('clinic.studio.maker_url'),
            config('clinic.studio.reader_url'),
            'https://strefaankiet.pl/',
            'https://strefabadan.pl',
            'https://www.instagram.com/strefabadan/',
            'https://www.facebook.com/strefabadan',
            'https://x.com/strefabadan',
            'https://wa.me/48512303100',
            'mailto:info@strefabadan.pl',
            config('marketing.open_source.license_url'),
            '/legal/terms',
            '/legal/privacy',
            '/legal/cookies',
            '/legal/dpa',
            '/legal/support-sla',
        ];

        if (app(Blog::class)->isAvailable()) {
            $expected[] = route('blog.index');
        }

        sort($actual);
        sort($expected);

        $this->assertSame($expected, $actual);
        $this->assertFileExists(public_path('studio/maker/index.html'));
        $this->assertFileExists(public_path('studio/reader/index.html'));
    }

    public function test_internal_links_and_anchors_on_every_marketing_page_resolve(): void
    {
        $origin = url('/');
        $documents = [];
        $fetch = function (string $path) use (&$documents): string {
            return $documents[$path] ??= (string) $this->get($path)->assertOk()->getContent();
        };

        foreach (self::MARKETING_PAGES as $page) {
            foreach ($this->links($fetch($page)) as $href) {
                if (str_starts_with($href, $origin)) {
                    $href = substr($href, strlen($origin)) ?: '/';
                }
                if (! str_starts_with($href, '/') && ! str_starts_with($href, '#')) {
                    continue;
                }
                [$path, $anchor] = array_pad(explode('#', $href, 2), 2, '');
                $path = $path === '' ? $page : $path;
                if (is_file(public_path(ltrim($path, '/')))) {
                    continue;
                }
                $html = $fetch($path);
                if ($anchor !== '') {
                    $this->assertStringContainsString('id="'.$anchor.'"', $html, "{$page} links to {$href}");
                }
            }
        }
    }

    public function test_landing_states_the_free_and_the_quoted_offer(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSeeInOrder(['<h1', 'Darmowy system eCRF open source do badań klinicznych', '</h1>'], false)
            ->assertSee('Dane z badania w jednym, uporządkowanym procesie.')
            ->assertSee('0 zł')
            ->assertSee('Poproś o wycenę')
            ->assertSee('data-crf-demo', false)
            ->assertSee('images/marketing/product/dashboard.webp', false)
            ->assertSee('images/marketing/product/subject-form.webp', false)
            ->assertSee('clinic-crf-package.v1')
            ->assertSee('href="'.config('clinic.studio.maker_url').'"', false)
            ->assertSee('href="'.config('clinic.studio.reader_url').'"', false)
            ->assertDontSee('studio.clinic.strefaankiet.pl', false)
            ->assertDontSee('reader.clinic.strefaankiet.pl', false)
            ->assertDontSee('href="'.route('login').'"', false)
            ->assertDontSee('data-contact-form', false)
            ->assertSee('9571090805')
            ->assertSee('366301057')
            ->assertSee('Wały Jagiellońskie 28/30, lok. 2')
            ->assertDontSee('https://strefaankiet.pl/legal/', false);
    }

    public function test_download_links_appear_only_after_the_repository_is_published(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Pierwsze publiczne wydanie kodu jest w przygotowaniu.')
            ->assertDontSee('Pobierz kod źródłowy')
            ->assertDontSee('git clone')
            ->assertDontSee('downloadUrl', false);

        $repository = 'https://code.example.test/clinic-ecrf';
        config(['marketing.open_source.repository_url' => $repository]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('Pierwsze publiczne wydanie kodu jest w przygotowaniu.')
            ->assertSee('Pobierz kod źródłowy')
            ->assertSee('git clone '.$repository)
            ->assertSee('"downloadUrl":"'.$repository.'"', false);
    }

    #[DataProvider('marketingPages')]
    public function test_marketing_page_has_complete_search_metadata(string $path): void
    {
        $html = (string) $this->get($path)->assertOk()->getContent();
        $canonical = url('/').($path === '/' ? '/' : $path);

        $this->assertSame(1, preg_match_all('/<h1\b/', $html));
        $this->assertStringContainsString('<link rel="canonical" href="'.$canonical.'">', $html);
        $this->assertStringContainsString('images/marketing/og-clinic-ecrf.png', $html);
        $this->assertSame(1, preg_match('/<title>([^<]+)<\/title>/', $html, $title));
        $this->assertLessThanOrEqual(65, mb_strlen(html_entity_decode($title[1])), $title[1]);
        $this->assertSame(1, preg_match('/<meta name="description" content="([^"]+)">/', $html, $description));
        $length = mb_strlen(html_entity_decode($description[1]));
        $this->assertGreaterThanOrEqual(70, $length, $description[1]);
        $this->assertLessThanOrEqual(165, $length, $description[1]);

        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);
        $this->assertNotEmpty($blocks[1]);
        foreach ($blocks[1] as $block) {
            $graph = json_decode($block, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('https://schema.org', $graph['@context'] ?? null);
        }
        $this->assertStringNotContainsString('<?php', $html);
    }

    #[DataProvider('marketingPages')]
    public function test_marketing_copy_is_affirmative_plain_polish(string $path): void
    {
        $html = (string) $this->get($path)->assertOk()->getContent();
        $copy = preg_replace('/<aside\b[^>]*data-analytics-consent.*?<\/aside>/isu', '', $html);
        $this->assertIsString($copy);
        $text = strip_tags(html_entity_decode($copy));

        $this->assertDoesNotMatchRegularExpression('/\b(?:nie|bez|brak)\b/ui', $text);
        $this->assertStringNotContainsString('—', $text);
    }

    /** @return array<string, array{string}> */
    public static function marketingPages(): array
    {
        return array_combine(self::MARKETING_PAGES, array_map(static fn (string $path): array => [$path], self::MARKETING_PAGES));
    }

    #[DataProvider('marketingPages')]
    public function test_marketing_page_names_one_publisher_and_shows_its_date(string $path): void
    {
        $html = (string) $this->get($path)->assertOk()->getContent();
        $updatedAt = config('marketing.updated_at.'.request()->route()->getName());
        $nodes = $this->structuredData($html);
        $byId = [];
        foreach ($nodes as $node) {
            $byId[$node['@id'] ?? ''][] = $node;
        }

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $updatedAt);
        $this->assertLessThanOrEqual(now()->toDateString(), $updatedAt);
        $this->assertStringContainsString('<time datetime="'.$updatedAt.'">', $html);

        $this->assertArrayHasKey('https://strefabadan.pl/#organization', $byId);
        $this->assertArrayHasKey('https://lukasz.szemiako.pl/#person', $byId);
        $this->assertStringNotContainsString('#organizacja', $html);
        $this->assertStringNotContainsString('FAQPage', $html);

        $page = url('/').($path === '/' ? '/' : $path);
        $this->assertSame($updatedAt, collect($byId[$page.'#strona'])->pluck('dateModified')->filter()->first());
        foreach ($nodes as $node) {
            if (isset($node['dateModified'])) {
                $this->assertSame($updatedAt, $node['dateModified']);
            }
        }
    }

    public function test_landing_defines_the_program_and_lists_checkable_facts(): void
    {
        $version = config('marketing.open_source.version');

        $this->get('/')
            ->assertSee('Clinic eCRF to program do zbierania danych w badaniach klinicznych.')
            ->assertSeeInOrder(['Clinic eCRF w skrócie', 'AGPL-3.0, 0 zł', $version.', kandydat techniczny', 'CDISC ODM-XML 1.3.2'])
            ->assertSee('Czy Clinic eCRF jest zwalidowany?')
            ->assertSee('Kto tworzy Clinic eCRF?');
    }

    public function test_pricing_page_gives_prices_with_a_source_and_a_date(): void
    {
        $html = (string) $this->get('/ile-kosztuje-ecrf')
            ->assertOk()
            ->assertSee('Licencja może kosztować 0 zł albo kilka tysięcy dolarów miesięcznie')
            ->assertSee('ceny sprawdzone 29 grudnia 2026')
            ->assertSee('Clinic eCRF to nasz program.')
            ->getContent();

        $links = $this->links($html);
        foreach ([
            'https://github.com/reliatec-gmbh/LibreClinica',
            'https://projectredcap.org/about/faq/',
            'https://www.openclinica.com/pricing/',
            'https://www.castoredc.com/pricing/',
            'https://www.abm.gov.pl/download/1/9141/RegulaminKonkursu-NBK25sig.pdf',
            route('ecrf-comparison'),
            route('white-label').'#wycena',
        ] as $source) {
            $this->assertContains($source, $links);
        }
    }

    public function test_comparison_and_guide_answer_the_question_before_the_details(): void
    {
        $this->get('/porownanie-systemow-ecrf')
            ->assertSeeInOrder(['</h1>', 'To zależy, kto prowadzi badanie.', '<table', 'Szukasz alternatywy dla REDCap?'], false)
            ->assertSee('https://projectredcap.org/join/termsofuse/', false);

        $this->get('/ecrf-co-to-jest')
            ->assertSeeInOrder(['id="roznice"', 'eCRF to formularze, a EDC to system, w którym te formularze działają.', 'id="inne-systemy"', 'ePRO', 'LIMS', 'CTMS', 'eTMF'], false);
    }

    public function test_public_site_export_dates_every_page_in_the_sitemap(): void
    {
        if (! is_dir(public_path('build'))) {
            $this->markTestSkipped('Eksport strony wymaga zbudowanych zasobów (npm run build).');
        }

        config(['app.url' => 'https://clinic.strefaankiet.pl']);
        URL::forceRootUrl('https://clinic.strefaankiet.pl');
        $output = 'storage/framework/testing/public-site-'.getmypid();
        $directory = base_path($output);

        try {
            $this->artisan('clinic:build-public-site', ['--output' => $output])->assertSuccessful();

            $sitemap = simplexml_load_string((string) File::get($directory.'/sitemap.xml'));
            $dates = [];
            foreach ($sitemap->url as $url) {
                $path = (string) parse_url((string) $url->loc, PHP_URL_PATH) ?: '/';
                $this->assertNotSame('', (string) $url->lastmod, $path);

                // Daty artykułów pochodzą z harmonogramu bloga i sprawdza je BlogTest.
                if ($path !== '/blog' && ! str_starts_with($path, '/blog/')) {
                    $dates[$path] = (string) $url->lastmod;
                }
            }

            $expected = [];
            foreach (self::MARKETING_PAGES as $path) {
                $route = app('router')->getRoutes()->match(Request::create($path));
                $expected[$path] = config('marketing.updated_at.'.$route->getName());
            }
            ksort($dates);
            ksort($expected);

            $this->assertSame($expected, $dates);
            $this->assertFileExists($directory.'/ile-kosztuje-ecrf/index.html');
            $this->assertStringContainsString('/ile-kosztuje-ecrf', (string) File::get($directory.'/llms.txt'));
        } finally {
            File::deleteDirectory($directory);
            File::deleteDirectory($directory.'-states');
        }
    }

    public function test_social_image_has_the_declared_size(): void
    {
        $this->assertSame([1200, 630], array_slice((array) getimagesize(public_path('images/marketing/og-clinic-ecrf.png')), 0, 2));
    }

    public function test_tutorials_are_public_and_each_quick_link_targets_a_guide(): void
    {
        $response = $this->get('/samouczki')->assertOk();
        $html = $response->getContent();

        foreach (['pierwsze-badanie', 'formularz', 'zatwierdzenie', 'zmiana-i-eksport'] as $id) {
            $this->assertSame(1, substr_count($html, 'id="'.$id.'"'));
            $response->assertSee('href="#'.$id.'"', false);
        }
        $response->assertSee('danych syntetycznych')
            ->assertSee('Zatwierdź niezależnie')
            ->assertSee('Maker projektuje formularze v2')
            ->assertSee('kwalifikację środowiska')
            ->assertDontSee('href="'.route('login').'"', false)
            ->assertDontSee('href="'.route('dashboard').'"', false);
    }

    public function test_embedded_studio_tools_ship_the_current_workflow_visual_and_brand_favicon(): void
    {
        foreach (['maker', 'reader'] as $tool) {
            $directory = public_path("studio/{$tool}");
            $index = file_get_contents("{$directory}/index.html");
            $manifest = file_get_contents("{$directory}/manifest.webmanifest");
            $serviceWorker = file_get_contents("{$directory}/sw.js");
            $workflowAssets = glob("{$directory}/assets/clinic-ecrf-workflow-*.webp");

            $this->assertIsString($index);
            $this->assertIsString($manifest);
            $this->assertIsString($serviceWorker);
            $this->assertStringContainsString('./strefabadan-favicon-v2.svg', $index);
            $this->assertStringContainsString('strefabadan-favicon-v2.svg', $manifest);
            $this->assertStringContainsString('./strefabadan-favicon-v2.svg', $serviceWorker);
            $this->assertStringNotContainsString('__CLINIC_CRF_BUILD_ID__', $serviceWorker);
            $this->assertFileExists("{$directory}/strefabadan-favicon-v2.svg");
            $this->assertNotEmpty($workflowAssets);
            $this->assertGreaterThan(100_000, filesize($workflowAssets[0]));
            $this->assertStringContainsString('./assets/'.basename($workflowAssets[0]), $serviceWorker);
        }
    }

    public function test_contact_and_quote_forms_prepare_a_message_for_the_visitor_to_send(): void
    {
        $this->get('/kontakt')
            ->assertOk()
            ->assertSee('Porozmawiajmy o Twoim badaniu.')
            ->assertSee('data-contact-form', false)
            ->assertSee('https://wa.me/48512303100', false)
            ->assertSee(route('white-label').'#wycena', false);

        $this->get('/white-label')
            ->assertOk()
            ->assertSee('data-brand-preview', false)
            ->assertSee('id="wycena"', false)
            ->assertSee('data-contact-form', false)
            ->assertSee('name="brand_name"', false)
            ->assertSee('name="brand_color"', false)
            ->assertSee('id="integracje"', false)
            ->assertSee('data-line="Integracje"', false);
    }

    public function test_footer_legal_links_open_local_public_documents(): void
    {
        foreach ([
            '/legal/terms' => 'Regulamin StrefaAnkiet',
            '/legal/privacy' => 'Polityka prywatności',
            '/legal/cookies' => 'Informacja o cookies Clinic eCRF',
            '/legal/dpa' => 'Umowa powierzenia przetwarzania danych',
            '/legal/support-sla' => 'Wsparcie i SLA',
        ] as $path => $title) {
            $this->get($path)
                ->assertOk()
                ->assertSee($title)
                ->assertSee('href="/legal/terms"', false)
                ->assertDontSee('https://strefaankiet.pl/legal/', false);
        }
    }

    public function test_self_hosted_installation_opens_the_application_and_hides_vendor_marketing(): void
    {
        config(['clinic.public_marketing_only' => false]);

        $this->get('/')->assertRedirect(route('dashboard'));

        foreach ([...array_diff(self::MARKETING_PAGES, ['/']), '/legal/terms', '/legal/privacy', '/legal/dpa'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    /** @return list<array<string, mixed>> */
    private function structuredData(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);
        $nodes = [];
        foreach ($blocks[1] as $block) {
            $graph = json_decode($block, true, flags: JSON_THROW_ON_ERROR);
            array_push($nodes, ...($graph['@graph'] ?? [$graph]));
        }

        return $nodes;
    }

    /** @return list<string> */
    private function links(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"]+)"/i', $html, $matches);

        return array_values(array_unique(array_map(
            static fn (string $href): string => html_entity_decode($href, ENT_QUOTES | ENT_HTML5),
            $matches[1],
        )));
    }
}
