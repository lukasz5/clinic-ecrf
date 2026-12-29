<?php

namespace App\Console\Commands;

use App\Http\Controllers\BlogController;
use App\Http\Controllers\PublicLegalDocumentController;
use App\Services\Marketing\Blog;
use App\Services\Marketing\BlogStateMap;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use RuntimeException;
use Throwable;

class BuildPublicSiteCommand extends Command
{
    protected $signature = 'clinic:build-public-site
        {--output=storage/app/public-site : Relative output directory inside the repository}';

    protected $description = 'Render the public marketing and legal pages as a database-free static site.';

    public function handle(Application $app, Filesystem $files, Router $router, Blog $blog, BlogStateMap $stateMap): int
    {
        $relativeOutput = trim((string) $this->option('output'));

        if ($relativeOutput === ''
            || str_starts_with($relativeOutput, DIRECTORY_SEPARATOR)
            || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $relativeOutput) === 1) {
            $this->error('The output directory must be a safe path relative to the repository.');

            return self::FAILURE;
        }

        $baseUrl = rtrim((string) config('app.url'), '/');
        if (! str_starts_with($baseUrl, 'https://')) {
            $this->error('APP_URL must use HTTPS for a public build.');

            return self::FAILURE;
        }

        $output = base_path($relativeOutput);
        // The rendered states of the blog contain unpublished articles, so they stay outside the web root.
        $statesOutput = $output.'-states';
        foreach ([$output, $statesOutput] as $directory) {
            $files->deleteDirectory($directory);
            $files->makeDirectory($directory, 0755, true);
        }

        config([
            'cache.default' => 'array',
            'clinic.public_marketing_only' => true,
            'queue.default' => 'sync',
            'session.driver' => 'array',
        ]);

        $pages = [
            '/' => ['index.html', fn (): string => view('landing')->render()],
            '/white-label' => ['white-label/index.html', fn (): string => view('white-label')->render()],
            '/ecrf-co-to-jest' => ['ecrf-co-to-jest/index.html', fn (): string => view('ecrf-guide')->render()],
            '/ile-kosztuje-ecrf' => ['ile-kosztuje-ecrf/index.html', fn (): string => view('ecrf-pricing')->render()],
            '/porownanie-systemow-ecrf' => ['porownanie-systemow-ecrf/index.html', fn (): string => view('ecrf-comparison')->render()],
            '/samouczki' => ['samouczki/index.html', fn (): string => view('tutorials')->render()],
            '/kontakt' => ['kontakt/index.html', fn (): string => view('contact')->render()],
        ];
        // Dokumenty prawne są dostępne ze stopki, ale nie walczą o pozycje w wyszukiwarce.
        $indexedPages = [];
        foreach (array_keys($pages) as $uri) {
            $name = $router->getRoutes()->match(Request::create($uri))->getName();
            $indexedPages[$uri] = (string) config("marketing.updated_at.{$name}");
        }

        foreach (array_keys((array) config('legal.documents')) as $document) {
            $pages['/legal/'.$document] = [
                'legal/'.$document.'/index.html',
                fn (): string => app(PublicLegalDocumentController::class)->show($document)->render(),
            ];
        }

        $render = function (string $uri, Closure $renderer) use ($app, $baseUrl, $router): string {
            $request = Request::create($baseUrl.$uri, 'GET', server: ['HTTPS' => 'on']);
            $route = $router->getRoutes()->match($request);
            $request->setRouteResolver(static fn () => $route);
            $app->instance('request', $request);
            app('url')->setRequest($request);
            Auth::forgetGuards();

            return $renderer();
        };

        try {
            foreach ($pages as $uri => [$target, $renderer]) {
                $this->write($files, $output.'/'.$target, $this->htmlDocument($uri, $render($uri, $renderer)));
            }

            foreach (['build', 'images', 'studio'] as $directory) {
                $source = public_path($directory);
                if (! $files->isDirectory($source)) {
                    throw new RuntimeException("Required public asset directory is missing: {$directory}");
                }

                $files->copyDirectory($source, $output.'/'.$directory);
            }

            foreach (['apple-touch-icon.png', 'favicon-512.png', 'favicon.ico'] as $file) {
                $source = public_path($file);
                if (! $files->isFile($source)) {
                    throw new RuntimeException("Required public asset is missing: {$file}");
                }

                $files->copy($source, $output.'/'.$file);
            }

            // Everything that changes when an article appears is rendered once per state of the site.
            // Nginx picks the state by date, so publishing needs no new build.
            $builtAt = time();
            $asOf = config('blog.as_of');
            $states = $blog->states();
            foreach ($states as $index => $state) {
                config(['blog.as_of' => $state['from']?->toIso8601String()]);
                $stateFiles = $this->renderState($blog, $render, $baseUrl, $indexedPages);

                foreach ($stateFiles as $target => $contents) {
                    $path = $statesOutput.'/states/'.$state['name'].'/'.$target;
                    $this->write($files, $path, $contents);
                    // Last-Modified has to grow with every state, or crawlers would get 304 for changed pages.
                    // The first state is served from deployment, so its time is the build.
                    touch($path, $index === 0 ? $builtAt : max($builtAt, $state['from']?->getTimestamp() ?? 0));

                    // The web root alone is the complete site from the day of deployment.
                    if ($index === 0) {
                        $this->write($files, $output.'/'.$target, $contents);
                    }
                }
            }
            config(['blog.as_of' => $asOf]);
            $files->put($statesOutput.'/site-state.conf', $stateMap->toNginx($states));

            $files->put($output.'/robots.txt', "User-agent: *\nDisallow:\n\nSitemap: {$baseUrl}/sitemap.xml\n");

            $files->put($output.'/release.json', json_encode([
                'release' => (string) env('ECRF_RELEASE', 'public-site'),
                'service' => 'clinic-ecrf-public',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        } catch (Throwable $exception) {
            $files->deleteDirectory($output);
            $files->deleteDirectory($statesOutput);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Public site rendered to '.$relativeOutput.'.');

        return self::SUCCESS;
    }

    /**
     * @param  Closure(string, Closure(): string): string  $render
     * @param  array<string, string>  $locations  Adres strony i dzień ostatniej zmiany treści.
     * @return array<string, string> Target path => contents for the current "blog.as_of" moment.
     */
    private function renderState(Blog $blog, Closure $render, string $baseUrl, array $locations): array
    {
        $rendered = [];

        if ($blog->isAvailable()) {
            $controller = app(BlogController::class);
            $articles = $blog->published();

            $rendered['blog/index.html'] = $this->htmlDocument('/blog', $render('/blog', fn (): string => $controller->index()->render()));
            $rendered['blog/feed.xml'] = $render('/blog/feed.xml', fn (): string => (string) $controller->feed()->getContent());
            $locations['/blog'] = $articles->max('modified_at')->toIso8601String();

            foreach ($articles as $slug => $article) {
                $rendered['blog/'.$slug.'/index.html'] = $this->htmlDocument(
                    $article['url'],
                    $render($article['url'], fn (): string => $controller->show($slug)->render()),
                );
                $locations[$article['url']] = $article['modified_at']->toIso8601String();
            }
        }

        // The sitemap lists the content pages in the same form as their canonical links.
        // The Studio app shells under /studio are not content pages.
        $rendered['sitemap.xml'] = $this->sitemap($baseUrl, $locations);
        $rendered['llms.txt'] = $render('/', fn (): string => view('llms')->render());

        return $rendered;
    }

    private function htmlDocument(string $uri, string $html): string
    {
        if (! str_starts_with(ltrim($html), '<!doctype html>')) {
            throw new RuntimeException("Rendered page {$uri} is not a complete HTML document.");
        }

        return $html;
    }

    private function write(Filesystem $files, string $path, string $contents): void
    {
        $files->makeDirectory(dirname($path), 0755, true, true);
        $files->put($path, $contents);
    }

    /**
     * @param  array<string, string|null>  $locations  URI => date of the last change, when known.
     */
    private function sitemap(string $baseUrl, array $locations): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($locations as $uri => $modifiedAt) {
            $location = $uri === '/' ? $baseUrl.'/' : $baseUrl.$uri;
            $xml .= '  <url><loc>'.htmlspecialchars($location, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>'
                .($modifiedAt === null ? '' : '<lastmod>'.$modifiedAt.'</lastmod>').'</url>'."\n";
        }

        return $xml.'</urlset>'."\n";
    }
}
