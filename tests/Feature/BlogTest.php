<?php

namespace Tests\Feature;

use App\Services\Marketing\Blog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Tests\Concerns\BuildsPublicSite;
use Tests\TestCase;

/**
 * Articles are not part of the public source release, so tests of the texts are skipped without
 * them. No slug or title is written here, because this file is published before the articles are.
 */
class BlogTest extends TestCase
{
    use BuildsPublicSite;

    protected function setUp(): void
    {
        parent::setUp();

        config(['clinic.public_marketing_only' => true, 'blog.as_of' => null]);
    }

    protected function tearDown(): void
    {
        $this->deletePublicSite();

        parent::tearDown();
    }

    public function test_nineteen_articles_appear_every_three_days_at_eight_in_poland(): void
    {
        $articles = $this->articles()->values();

        // The dates themselves are not repeated here: moving the start is one line in schedule.php.
        $schedule = require config('blog.path').'/schedule.php';
        $this->assertGreaterThanOrEqual(19, $articles->count());
        $this->assertSame($schedule['articles'], $articles->pluck('slug')->all());
        $this->assertSame($schedule['start'], $articles->first()['published_at']->toDateString());

        foreach ($articles as $index => $article) {
            $this->assertSame('08:00 Europe/Warsaw', $article['published_at']->format('H:i e'));
            if ($index > 0) {
                $this->assertSame(3.0, $articles[$index - 1]['published_at']->diffInDays($article['published_at']));
            }
        }
    }

    public function test_one_build_shows_each_article_from_its_date_and_hides_later_ones_everywhere(): void
    {
        $articles = $this->articles()->values();
        $this->buildPublicSite();

        $this->assertDirectoryDoesNotExist(base_path($this->siteOutput.'/states'));
        $this->assertVisible($articles, 1, $articles->first()['published_at']->subDays(4));

        foreach ($articles as $index => $article) {
            // One second before eight the previous state is still served.
            $this->assertVisible($articles, max(1, $index), $article['published_at']->subSecond());
            $this->assertVisible($articles, $index + 1, $article['published_at']);
        }

        $this->assertVisible($articles, $articles->count(), $articles->last()['published_at']->addYears(4)->addMonths(5));
    }

    public function test_the_web_root_alone_contains_no_scheduled_article(): void
    {
        $articles = $this->articles()->values();
        $this->buildPublicSite();

        $contents = collect(File::allFiles(base_path($this->siteOutput)))
            ->map(fn ($file): string => $file->getRelativePathname()."\n".$file->getContents())
            ->implode("\n");

        $this->assertStringContainsString($articles[0]['slug'], $contents);
        foreach ($articles->slice(1) as $article) {
            $this->assertStringNotContainsString($article['slug'], $contents);
            $this->assertStringNotContainsString(e($article['title']), $contents);
        }
    }

    public function test_a_later_build_serves_the_same_schedule(): void
    {
        $articles = $this->articles()->values();
        $this->travelTo($articles[9]['published_at']->addHour());
        $this->buildPublicSite();

        $this->assertVisible($articles, 1, $articles[0]['published_at']);
        $this->assertVisible($articles, 10, $articles[9]['published_at']->addHour());
        $this->assertVisible($articles, 11, $articles[10]['published_at']);
        $this->assertNull(config('blog.as_of'));
    }

    public function test_internal_links_and_anchors_work_on_the_publication_date(): void
    {
        $articles = $this->articles()->values();
        $this->buildPublicSite();

        foreach ($articles as $article) {
            $moment = $article['published_at'];
            foreach ([$article['url'], '/blog'] as $page) {
                foreach ($this->hrefs($this->visit($page, $moment)['body']) as $href) {
                    $href = str_starts_with($href, self::SITE_URL) ? (substr($href, strlen(self::SITE_URL)) ?: '/') : $href;
                    if (! str_starts_with($href, '/') && ! str_starts_with($href, '#')) {
                        continue;
                    }
                    [$path, $anchor] = array_pad(explode('#', $href, 2), 2, '');
                    if (str_starts_with($path, '/build/') || str_starts_with($path, '/studio/')) {
                        continue;
                    }
                    $target = $this->visit($path === '' ? $page : $path, $moment);
                    $this->assertSame(200, $target['status'], "{$page} links to {$href}");
                    if ($anchor !== '') {
                        $this->assertStringContainsString('id="'.$anchor.'"', $target['body'], "{$page} links to {$href}");
                    }
                }
            }
        }
    }

    public function test_every_article_links_to_a_site_page_and_only_to_earlier_articles(): void
    {
        $articles = $this->articles();
        $pages = ['/', '/white-label', '/ecrf-co-to-jest', '/porownanie-systemow-ecrf', '/samouczki', '/kontakt'];

        foreach ($articles as $slug => $article) {
            preg_match_all('/\]\((\/[^)\s]*)\)/', $article['markdown'], $matches);
            $paths = array_map(fn (string $href): string => explode('#', $href)[0], $matches[1]);

            $this->assertNotEmpty(array_intersect($paths, $pages), "{$slug} links to no page of the site");
            $this->assertContains(explode('#', $article['page']['path'])[0], $pages, $slug);

            $linked = array_filter($paths, fn (string $path): bool => str_starts_with($path, '/blog/'));
            foreach ([...array_map(fn (string $path): string => substr($path, 6), $linked), ...$article['related']] as $target) {
                $this->assertTrue($articles->has($target), "{$slug} refers to an unknown article");
                $this->assertLessThan($article['position'], $articles[$target]['position'], "{$slug} refers to a later article");
            }
        }
    }

    public function test_metadata_is_complete_and_unique(): void
    {
        $articles = $this->articles();
        $this->buildPublicSite();

        foreach (['title', 'seo_title', 'description', 'question', 'lead'] as $key) {
            $this->assertCount($articles->count(), $articles->pluck($key)->filter()->unique(), "Repeated or empty {$key}");
        }

        foreach ($articles as $slug => $article) {
            $url = self::SITE_URL.$article['url'];
            $html = $this->visit($article['url'], $article['published_at'])['body'];

            $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug);
            $this->assertLessThanOrEqual(65, mb_strlen($article['seo_title']), $slug);
            $this->assertGreaterThanOrEqual(110, mb_strlen($article['description']), $slug);
            $this->assertLessThanOrEqual(160, mb_strlen($article['description']), $slug);

            $this->assertSame(1, preg_match_all('/<h1\b/', $html), $slug);
            $this->assertSame(1, substr_count($html, 'BreadcrumbList'), $slug);
            foreach ([
                '<title>'.e($article['seo_title']).'</title>',
                '<meta name="description" content="'.e($article['description']).'">',
                '<link rel="canonical" href="'.$url.'">',
                '<meta property="og:type" content="article">',
                '<meta property="og:title" content="'.e($article['title']).'">',
                '<meta property="og:url" content="'.$url.'">',
                'og-clinic-ecrf.png',
                'Zespół StrefyBadań',
            ] as $expected) {
                $this->assertStringContainsString($expected, $html, $slug);
            }

            $posting = $this->graph($html, 'BlogPosting');
            $this->assertSame($article['title'], $posting['headline']);
            $this->assertSame($article['published_at']->toIso8601String(), $posting['datePublished']);
            $this->assertSame($url, $posting['url']);
            $this->assertStringNotContainsString('marketing-analytics', $html, 'Analytics runs only on the landing page.');
        }
    }

    public function test_the_text_follows_the_writing_rules_that_can_be_checked(): void
    {
        foreach ($this->articles() as $slug => $article) {
            $prose = (string) preg_replace('/```.*?```/s', '', $article['markdown']);
            $text = implode("\n", [$article['title'], $article['seo_title'], $article['description'], $article['question'], $article['lead'], $prose]);

            $this->assertDoesNotMatchRegularExpression('/—|\s–\s/u', $text, "{$slug}: dash inside a sentence");
            $this->assertDoesNotMatchRegularExpression('/\b(?:kompleksow|innowacyjn|kluczow|intuicyjn|bezproblemow)\w*/iu', $text, $slug);
            $this->assertDoesNotMatchRegularExpression('/^# /m', $prose, "{$slug}: the H1 comes from the metadata");
            $this->assertGreaterThan(600, count((array) preg_split('/\s+/u', $prose)), $slug);
            $this->assertStringContainsString('](https://', $prose, "{$slug}: no source");
            $this->assertCount(count((array) preg_grep('/^## /', explode("\n", $prose))), app(Blog::class)->render($article)['toc'], "{$slug}: repeated heading");
        }
    }

    public function test_the_dynamic_route_hides_scheduled_articles_too(): void
    {
        $articles = $this->articles()->values();
        $this->travelTo($articles[3]['published_at']);

        $this->get('/blog')->assertOk()->assertSee($articles[3]['title'])->assertDontSee($articles[4]['title']);
        $this->get($articles[3]['url'])->assertOk();
        $this->get($articles[4]['url'])->assertNotFound();
        $this->get('/blog/feed.xml')->assertOk()->assertDontSee($articles[4]['slug']);
    }

    public function test_the_site_works_without_the_articles(): void
    {
        config(['blog.path' => storage_path('framework/testing/no-blog')]);
        $this->buildPublicSite();

        $this->assertFalse(app(Blog::class)->isAvailable());
        $this->assertStringContainsString('default "00";', $this->stateMap());
        $this->assertStringNotContainsString('"~', $this->stateMap());

        $now = CarbonImmutable::parse('2027-03-01', 'UTC');
        $this->assertSame(404, $this->visit('/blog', $now)['status']);
        $this->assertSame(404, $this->visit('/blog/feed.xml', $now)['status']);
        $this->assertStringContainsString('<loc>'.self::SITE_URL.'/kontakt</loc>', $this->visit('/sitemap.xml', $now)['body']);
        foreach (['/', '/kontakt', '/sitemap.xml', '/llms.txt'] as $page) {
            $response = $this->visit($page, $now);
            $this->assertSame(200, $response['status']);
            $this->assertStringNotContainsString('/blog', $response['body'], $page);
        }

        $this->get('/blog')->assertNotFound();
        $this->get('/blog/feed.xml')->assertNotFound();
    }

    public function test_an_installation_of_the_application_has_no_blog(): void
    {
        config(['clinic.public_marketing_only' => false]);

        foreach (['/blog', '/blog/feed.xml', '/blog/dowolny-adres'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_the_public_source_release_leaves_the_articles_out(): void
    {
        $this->assertStringContainsString(
            "/resources/content/blog export-ignore\n",
            File::get(base_path('.gitattributes')),
        );
    }

    /** @return Collection<string, array<string, mixed>> */
    private function articles(): Collection
    {
        $articles = app(Blog::class)->all();
        if ($articles->isEmpty()) {
            $this->markTestSkipped('The blog articles are not part of this source release.');
        }

        return $articles;
    }

    /** @param  Collection<int, array<string, mixed>>  $articles */
    private function assertVisible(Collection $articles, int $count, CarbonImmutable $moment): void
    {
        $label = $moment->toIso8601String();
        $list = $this->visit('/blog', $moment)['body'];
        $feed = $this->visit('/blog/feed.xml', $moment)['body'];
        $sitemap = $this->visit('/sitemap.xml', $moment)['body'];
        $llms = $this->visit('/llms.txt', $moment)['body'];
        $everything = $list.$feed.$sitemap.$llms;

        $this->assertNotFalse(simplexml_load_string($feed), $label);
        $this->assertNotFalse(simplexml_load_string($sitemap), $label);

        foreach ($articles as $index => $article) {
            $url = self::SITE_URL.$article['url'];
            $page = $this->visit($article['url'], $moment);

            if ($index < $count) {
                $this->assertSame(200, $page['status'], "{$label} {$article['slug']}");
                $this->assertStringContainsString('href="'.$url.'"', $list, $label);
                $this->assertStringContainsString("<link>{$url}</link>", $feed, $label);
                $this->assertStringContainsString("<loc>{$url}</loc>", $sitemap, $label);
                $this->assertStringContainsString("({$url})", $llms, $label);
                $everything .= $page['body'];
            } else {
                $this->assertSame(404, $page['status'], "{$label} {$article['slug']}");
            }
        }

        foreach ($articles->slice($count) as $article) {
            $this->assertStringNotContainsString($article['slug'], $everything, $label);
            $this->assertStringNotContainsString(e($article['title']), $everything, $label);
        }
    }

    /** @return list<string> */
    private function hrefs(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"]+)"/i', $html, $matches);

        return array_values(array_unique(array_map(
            static fn (string $href): string => html_entity_decode($href, ENT_QUOTES | ENT_HTML5),
            $matches[1],
        )));
    }

    /** @return array<string, mixed> */
    private function graph(string $html, string $type): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);
        foreach ($blocks[1] as $block) {
            $graph = json_decode($block, true, flags: JSON_THROW_ON_ERROR);
            if (($graph['@type'] ?? null) === $type) {
                return $graph;
            }
        }

        $this->fail("No {$type} structured data.");
    }
}
