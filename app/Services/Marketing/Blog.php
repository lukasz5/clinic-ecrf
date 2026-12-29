<?php

namespace App\Services\Marketing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use RuntimeException;

/**
 * Articles of the public site. schedule.php in the content directory is the only place with dates:
 * a start, a step in days and an ordered list of slugs. Without that directory the blog is empty.
 */
final class Blog
{
    /** @var array<string, Collection<string, array<string, mixed>>> */
    private array $loaded = [];

    public function isAvailable(): bool
    {
        return $this->all()->isNotEmpty();
    }

    /**
     * @return Collection<string, array<string, mixed>> Every article, oldest first, including scheduled ones.
     */
    public function all(): Collection
    {
        $directory = rtrim((string) config('blog.path'), '/');

        return $this->loaded[$directory] ??= $this->load($directory);
    }

    /**
     * @return Collection<string, array<string, mixed>> Public articles, newest first.
     */
    public function published(): Collection
    {
        $asOf = $this->asOf();

        // The first article is public from deployment, so the blog is never empty.
        return $this->all()
            ->filter(fn (array $article): bool => $article['position'] === 1 || $article['published_at']->lessThanOrEqualTo($asOf))
            ->reverse();
    }

    /**
     * Articles chosen in the metadata and later ones that point back to this article.
     *
     * @param  array<string, mixed>  $article
     * @return Collection<string, array<string, mixed>>
     */
    public function related(array $article, int $limit = 4): Collection
    {
        return $this->published()
            ->filter(fn (array $other): bool => in_array($other['slug'], $article['related'], true)
                || in_array($article['slug'], $other['related'], true))
            ->take($limit);
    }

    /**
     * The site changes only when an article appears, so one state per article is enough.
     *
     * @return list<array{name: string, from: CarbonImmutable|null}> "from" is null only when there is no blog.
     */
    public function states(): array
    {
        if (! $this->isAvailable()) {
            return [['name' => '00', 'from' => null]];
        }

        return $this->all()->values()->map(fn (array $article): array => [
            'name' => sprintf('%02d', $article['position']),
            'from' => $article['published_at']->utc(),
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $article
     * @return array{html: string, toc: array<string, string>}
     */
    public function render(array $article): array
    {
        $toc = [];
        $html = Str::markdown($article['markdown'], [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'external_link' => [
                'internal_hosts' => [(string) parse_url((string) config('app.url'), PHP_URL_HOST)],
                'nofollow' => '',
                'noopener' => 'external',
                'noreferrer' => '',
            ],
        ], [new ExternalLinkExtension]);

        $html = (string) preg_replace_callback('/<h2>(.*?)<\/h2>/s', function (array $match) use (&$toc): string {
            $label = html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5);
            $id = Str::slug($label);
            $toc[$id] = $label;

            return '<h2 id="'.$id.'">'.$match[1].'</h2>';
        }, $html);

        // "- [ ]" in Markdown becomes a printable checklist; the boxes are drawn in CSS.
        $html = str_replace("<ul>\n<li><input disabled=\"\" type=\"checkbox\">", "<ul class=\"checklist\">\n<li><input disabled=\"\" type=\"checkbox\">", $html);
        $html = (string) preg_replace('/<input disabled="" type="checkbox">\s*/', '', $html);
        $html = str_replace(
            ['<table>', '</table>', '<th>'],
            ['<div class="table-scroll" role="region" aria-label="Tabela" tabindex="0"><table>', '</table></div>', '<th scope="col">'],
            $html,
        );

        return ['html' => $html, 'toc' => $toc];
    }

    private function asOf(): CarbonImmutable
    {
        $asOf = config('blog.as_of');

        return $asOf === null || $asOf === '' ? CarbonImmutable::now() : CarbonImmutable::parse($asOf, 'Europe/Warsaw');
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    private function load(string $directory): Collection
    {
        if (! is_file($directory.'/schedule.php')) {
            return collect();
        }

        $schedule = require $directory.'/schedule.php';
        $start = CarbonImmutable::parse($schedule['start'].' '.$schedule['time'], $schedule['timezone']);

        return collect($schedule['articles'])->values()->mapWithKeys(function (string $slug, int $index) use ($directory, $schedule, $start): array {
            foreach (['.php', '.md'] as $extension) {
                if (! is_file($directory.'/'.$slug.$extension)) {
                    throw new RuntimeException("Blog article file is missing: {$slug}{$extension}");
                }
            }

            $metadata = require $directory.'/'.$slug.'.php';
            // addDays keeps the wall-clock hour, also when the series crosses a clock change.
            $publishedAt = $start->addDays($index * (int) $schedule['step_days']);
            $updatedAt = isset($metadata['updated'])
                ? CarbonImmutable::parse($metadata['updated'].' '.$schedule['time'], $schedule['timezone'])
                : $publishedAt;

            return [$slug => [
                ...$metadata,
                'slug' => $slug,
                'position' => $index + 1,
                'url' => '/blog/'.$slug,
                'related' => $metadata['related'] ?? [],
                'published_at' => $publishedAt,
                'modified_at' => $updatedAt->max($publishedAt),
                'markdown' => (string) file_get_contents($directory.'/'.$slug.'.md'),
            ]];
        });
    }
}
