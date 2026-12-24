<?php

namespace App\Console\Commands;

use App\Http\Controllers\PublicLegalDocumentController;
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

    public function handle(Application $app, Filesystem $files, Router $router): int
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
        $files->deleteDirectory($output);
        $files->makeDirectory($output, 0755, true);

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
            '/porownanie-systemow-ecrf' => ['porownanie-systemow-ecrf/index.html', fn (): string => view('ecrf-comparison')->render()],
            '/samouczki' => ['samouczki/index.html', fn (): string => view('tutorials')->render()],
            '/kontakt' => ['kontakt/index.html', fn (): string => view('contact')->render()],
        ];
        // Dokumenty prawne są dostępne ze stopki, ale nie walczą o pozycje w wyszukiwarce.
        $indexedUris = array_keys($pages);

        foreach (array_keys((array) config('legal.documents')) as $document) {
            $pages['/legal/'.$document] = [
                'legal/'.$document.'/index.html',
                fn (): string => app(PublicLegalDocumentController::class)->show($document)->render(),
            ];
        }

        try {
            foreach ($pages as $uri => [$target, $renderer]) {
                $request = Request::create($baseUrl.$uri, 'GET', server: ['HTTPS' => 'on']);
                $route = $router->getRoutes()->match($request);
                $request->setRouteResolver(static fn () => $route);
                $app->instance('request', $request);
                app('url')->setRequest($request);
                Auth::forgetGuards();

                $html = $renderer();
                if (! str_starts_with(ltrim($html), '<!doctype html>')) {
                    throw new RuntimeException("Rendered page {$uri} is not a complete HTML document.");
                }

                $targetPath = $output.'/'.$target;
                $files->makeDirectory(dirname($targetPath), 0755, true, true);
                $files->put($targetPath, $html);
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

            // The sitemap lists the content pages in the same form as their
            // canonical links. The Studio app shells under /studio are not
            // content pages.
            $files->put($output.'/sitemap.xml', $this->sitemap($baseUrl, $indexedUris));
            $files->put($output.'/llms.txt', view('llms')->render());
            $files->put($output.'/robots.txt', "User-agent: *\nDisallow:\n\nSitemap: {$baseUrl}/sitemap.xml\n");

            $files->put($output.'/release.json', json_encode([
                'release' => (string) env('ECRF_RELEASE', 'public-site'),
                'service' => 'clinic-ecrf-public',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        } catch (Throwable $exception) {
            $files->deleteDirectory($output);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Public site rendered to '.$relativeOutput.'.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $uris
     */
    private function sitemap(string $baseUrl, array $uris): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($uris as $uri) {
            $location = $uri === '/' ? $baseUrl.'/' : $baseUrl.$uri;
            $xml .= '  <url><loc>'.htmlspecialchars($location, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc></url>'."\n";
        }

        return $xml.'</urlset>'."\n";
    }
}
