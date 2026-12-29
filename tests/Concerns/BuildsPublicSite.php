<?php

namespace Tests\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Runs the real build command and answers requests the way docker/nginx/public.conf does. The
 * location pattern, the root and the date map are read from the files used in production, so the
 * tests cover the same rules. It is still a simulation: Nginx itself is not started.
 */
trait BuildsPublicSite
{
    private const SITE_URL = 'https://clinic.example.test';

    private string $siteOutput = '';

    private string $sitePublicPath = '';

    private function buildPublicSite(): void
    {
        $id = Str::lower(Str::random(12));
        $this->siteOutput = 'storage/framework/testing/public-site-'.$id;
        $this->sitePublicPath = storage_path('framework/testing/public-'.$id);

        foreach (['build', 'images', 'studio'] as $directory) {
            File::ensureDirectoryExists($this->sitePublicPath.'/'.$directory);
        }
        foreach (['apple-touch-icon.png', 'favicon-512.png', 'favicon.ico'] as $file) {
            File::put($this->sitePublicPath.'/'.$file, 'test');
        }

        $this->withoutVite();
        $this->app->usePublicPath($this->sitePublicPath);
        config(['app.url' => self::SITE_URL]);

        $this->artisan('clinic:build-public-site', ['--output' => $this->siteOutput])->assertSuccessful();
    }

    private function deletePublicSite(): void
    {
        if ($this->siteOutput !== '') {
            File::deleteDirectory(base_path($this->siteOutput));
            File::deleteDirectory(base_path($this->siteOutput.'-states'));
            File::deleteDirectory($this->sitePublicPath);
        }
    }

    private function stateMap(): string
    {
        return File::get(base_path($this->siteOutput.'-states/site-state.conf'));
    }

    /** The value of $clinic_site_state at the given moment. */
    private function stateAt(CarbonImmutable $moment): string
    {
        $map = $this->stateMap();
        // The container runs in UTC, so $time_iso8601 looks like 2026-12-28T07:00:00+00:00.
        $time = $moment->utc()->format('Y-m-d\TH:i:sP');

        preg_match_all('/^\s+"~([^"]+)" "(\d{2})";$/m', $map, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $pattern, $state]) {
            if (preg_match('#'.$pattern.'#', $time) === 1) {
                return $state;
            }
        }

        $this->assertSame(1, preg_match('/^\s+default "(\d{2})";$/m', $map, $default));

        return $default[1];
    }

    /** @return array{status: int, body: string} */
    private function visit(string $uri, CarbonImmutable $moment): array
    {
        $path = explode('?', explode('#', $uri)[0])[0];
        $nginx = File::get(base_path('docker/nginx/public.conf'));

        $this->assertSame(1, preg_match('/location ~ (\S+) \{\s+root (\S+);\s+expires \w+;\s+try_files \$uri \$uri\/index\.html =404;/', $nginx, $location));
        $this->assertSame('/usr/share/nginx/states/$clinic_site_state', $location[2]);

        $root = preg_match('#'.$location[1].'#', $path) === 1
            ? base_path($this->siteOutput.'-states/states/'.$this->stateAt($moment))
            : base_path($this->siteOutput);

        foreach ([$path, rtrim($path, '/').'/index.html'] as $candidate) {
            if (is_file($root.$candidate)) {
                return ['status' => 200, 'body' => File::get($root.$candidate)];
            }
        }

        return ['status' => 404, 'body' => ''];
    }
}
