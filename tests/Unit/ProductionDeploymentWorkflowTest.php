<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ProductionDeploymentWorkflowTest extends TestCase
{
    public function test_production_workflow_builds_scans_signs_and_deploys_two_immutable_images(): void
    {
        $workflow = $this->read('.forgejo/workflows/production.yml');

        self::assertStringContainsString('target: runtime', $workflow);
        self::assertStringContainsString('target: web', $workflow);
        self::assertStringContainsString('${{ steps.app_build.outputs.digest }}', $workflow);
        self::assertStringContainsString('${{ steps.web_build.outputs.digest }}', $workflow);
        self::assertStringContainsString('provenance: true', $workflow);
        self::assertStringContainsString('sbom: true', $workflow);
        self::assertStringContainsString('aquasec/trivy:0.67.2@sha256:', $workflow);
        self::assertStringContainsString('apt-get install --yes --no-install-recommends gettext-base', $workflow);
        self::assertStringContainsString('cosign sign --yes --key env://COSIGN_PRIVATE_KEY', $workflow);
        self::assertStringContainsString('cosign verify --key /tmp/clinic-ecrf-cosign.pub', $workflow);
        self::assertStringContainsString("vars.AUTO_DEPLOY_PRODUCTION == 'true'", $workflow);
        self::assertStringContainsString("github.ref == 'refs/heads/master'", $workflow);
    }

    public function test_deploy_script_preserves_the_regulated_release_order(): void
    {
        $deploy = $this->read('ops/deploy.sh');

        $backup = strpos($deploy, 'php artisan clinic:backup --no-interaction');
        $migration = strpos($deploy, 'php artisan migrate --isolated --force --no-interaction');
        $roles = strpos($deploy, "app worker scheduler\n");
        $gate = strpos($deploy, '--exit-code-from release-gate');
        $web = strpos($deploy, '--scale web="$web_replicas"');
        $smoke = strpos($deploy, 'run_public_smoke');

        self::assertNotFalse($backup);
        self::assertNotFalse($migration);
        self::assertNotFalse($roles);
        self::assertNotFalse($gate);
        self::assertNotFalse($web);
        self::assertNotFalse($smoke);
        self::assertTrue($backup < $migration);
        self::assertTrue($migration < $roles);
        self::assertTrue($roles < $gate);
        self::assertTrue($gate < $web);
        self::assertStringContainsString('Schema or runtime may have changed; retaining maintenance mode', $deploy);
        self::assertStringNotContainsString('migrate:rollback', $deploy);
        self::assertStringNotContainsString('migrate:fresh', $deploy);
    }

    public function test_controlled_rollback_never_rolls_back_the_database_schema(): void
    {
        $workflow = $this->read('.forgejo/workflows/rollback.yml');
        $script = $this->read('ops/rollback.sh');

        self::assertStringContainsString('test "$CONFIRMATION" = "ROLLBACK"', $workflow);
        self::assertStringContainsString('Verify explicit rollback image signatures', $workflow);
        self::assertStringContainsString('RUN_MIGRATIONS=false', $script);
        self::assertStringNotContainsString('migrate:rollback', $workflow.$script);
        self::assertStringNotContainsString('db:wipe', $workflow.$script);
    }

    public function test_public_workflow_builds_scans_signs_and_deploys_one_static_image(): void
    {
        $workflow = $this->read('.forgejo/workflows/public.yml');

        self::assertStringContainsString('target: public', $workflow);
        self::assertStringContainsString('ECRF_RELEASE=${{ github.sha }}', $workflow);
        self::assertStringContainsString('${{ steps.public_build.outputs.digest }}', $workflow);
        self::assertStringContainsString('aquasec/trivy:0.67.2@sha256:', $workflow);
        self::assertStringContainsString('cosign sign --yes --key env://COSIGN_PRIVATE_KEY', $workflow);
        self::assertStringContainsString("vars.AUTO_DEPLOY_PUBLIC == 'true'", $workflow);
        self::assertStringContainsString('ops/deploy-public.sh', $workflow);
        self::assertStringNotContainsString('AUTO_DEPLOY_PRODUCTION', $workflow);
    }

    public function test_public_compose_isolated_from_the_clinical_runtime(): void
    {
        $compose = $this->read('docker-compose.public.yml');
        $dockerfile = $this->read('Dockerfile');

        self::assertStringContainsString('clinic.mode: public-marketing-only', $compose);
        self::assertStringContainsString('traefik.http.routers.clinic-ecrf-public.rule', $compose);
        self::assertStringContainsString('read_only: true', $compose);
        self::assertStringNotContainsString('postgres', $compose);
        self::assertStringNotContainsString('redis', $compose);
        self::assertStringNotContainsString('php-fpm', $compose);
        self::assertStringContainsString('AS public', $dockerfile);
        self::assertStringContainsString('USER nginx', $dockerfile);
    }

    public function test_public_nginx_serves_extensionless_pages_without_directory_redirects(): void
    {
        $nginx = $this->read('docker/nginx/public.conf');

        self::assertStringContainsString('absolute_redirect off;', $nginx);
        self::assertStringContainsString('try_files $uri $uri/index.html $uri/ =404;', $nginx);
        self::assertStringNotContainsString('try_files $uri $uri/ =404;', $nginx);
    }

    public function test_public_nginx_relaxes_analytics_csp_only_for_the_landing_request(): void
    {
        $nginx = $this->read('docker/nginx/public.conf');

        self::assertStringContainsString('map $request_uri $clinic_content_security_policy', $nginx);
        self::assertStringContainsString('~^/(?:index\\.html)?(?:\\?.*)?$', $nginx);
        self::assertSame(1, substr_count($nginx, 'https://www.googletagmanager.com'));
        self::assertStringContainsString("default \"default-src 'self';", $nginx);
    }

    public function test_public_image_publishes_blog_articles_by_date_and_checks_nginx_during_the_build(): void
    {
        $nginx = $this->read('docker/nginx/public.conf');
        $dockerfile = $this->read('Dockerfile');
        $workflow = $this->read('.forgejo/workflows/public.yml');
        $deploy = $this->read('ops/deploy-public.sh');

        self::assertStringContainsString('root /usr/share/nginx/states/$clinic_site_state;', $nginx);
        self::assertStringContainsString('try_files $uri $uri/index.html =404;', $nginx);
        self::assertStringNotContainsString('map $time_iso8601', $nginx, 'The date map is generated by the build command.');
        self::assertLessThan(
            strpos($nginx, 'location / {'),
            strpos($nginx, 'location ~ ^/(?:blog'),
        );

        $public = substr($dockerfile, (int) strrpos($dockerfile, "\nFROM "));
        self::assertStringContainsString('ENV TZ=UTC', $public);
        self::assertStringContainsString('/public-site-states/states /usr/share/nginx/states', $public);
        self::assertStringContainsString('/public-site-states/site-state.conf /etc/nginx/conf.d/site-state.conf', $public);
        self::assertStringNotContainsString('/usr/share/nginx/html/states', $public);
        self::assertLessThan(strpos($public, 'RUN nginx -t'), strpos($public, 'USER nginx'));

        self::assertStringContainsString('map $time_iso8601 $clinic_site_state {', $workflow);
        self::assertStringContainsString("grep -Fq 'RUN nginx -t' Dockerfile", $workflow);
        self::assertStringContainsString('"$base/blog/feed.xml"', $deploy);
        self::assertStringContainsString('"$base/states/01/sitemap.xml"', $deploy);
    }

    public function test_public_rollback_requires_confirmation_and_never_touches_the_schema(): void
    {
        $workflow = $this->read('.forgejo/workflows/rollback-public.yml');
        $script = $this->read('ops/rollback-public.sh');

        self::assertStringContainsString('test "$CONFIRMATION" = "ROLLBACK"', $workflow);
        self::assertStringContainsString('Verify explicit public image signature', $workflow);
        self::assertStringNotContainsString('migrate', $workflow.$script);
        self::assertStringNotContainsString('database', $workflow.$script);
    }

    public function test_ci_uses_an_isolated_postgresql_service_without_binding_host_port_5432(): void
    {
        $ci = $this->read('.forgejo/workflows/ci.yml');
        $quality = $this->read('.forgejo/workflows/quality.yml');

        self::assertStringContainsString('DB_HOST: postgres', $ci);
        self::assertStringNotContainsString('- 5432:5432', $ci);
        self::assertStringContainsString('runs-on: docker', $ci);
        self::assertStringContainsString('https://github.com/shivammathur/setup-php@f3e473d', $ci);
        self::assertStringNotContainsString('uses: shivammathur/setup-php@v', $ci);
        self::assertStringContainsString('inspect - < tests/load/baseline.js', $ci);
        self::assertStringNotContainsString('$PWD/tests/load', $ci);
        self::assertStringContainsString('cp composer.lock artifacts/composer-dependencies.json', $ci);
        self::assertStringContainsString('cp package-lock.json artifacts/npm-dependencies.json', $ci);
        self::assertStringNotContainsString('composer show --locked', $ci);
        self::assertStringNotContainsString('npm ls --all', $ci);
        self::assertStringContainsString('upload-artifact@c6a3b2bd78b3985e4b2f15397fec357f0fd808de', $ci);
        self::assertStringContainsString('docker build --target public --tag clinic-ecrf-public:ci .', $ci);
        self::assertStringContainsString('python3 scripts/test-public-image.py clinic-ecrf-public:ci', $ci);
        self::assertStringNotContainsString('upload-artifact@ea165f8d65b6e75b540449e92b4886f43607fa02', $ci);
        self::assertStringContainsString("cp .env.example .env\n          docker compose", $quality);
        self::assertLessThan(
            strpos($quality, 'Rendered accessibility regression tests'),
            strpos($quality, 'Compile accessible styles'),
        );
        self::assertLessThan(
            strpos($ci, 'Backend tests on SQLite'),
            strpos($ci, 'Install, build and audit frontend'),
        );
    }

    public function test_external_actions_and_job_containers_are_immutably_pinned(): void
    {
        foreach (glob($this->root().'/.forgejo/workflows/*.yml') ?: [] as $file) {
            $workflow = file_get_contents($file);

            self::assertIsString($workflow, "Unable to read workflow: {$file}");
            self::assertDoesNotMatchRegularExpression('/uses:\s+\S+@v\d+/i', $workflow, $file);
            self::assertStringNotContainsString('$PWD/tests/load', $workflow, $file);
            self::assertStringNotContainsString('cache: npm', $workflow, $file);

            preg_match_all('/^\s*container:\s*(\S+)/m', $workflow, $containers);
            foreach ($containers[1] as $container) {
                self::assertStringContainsString('@sha256:', $container, $file);
            }
        }
    }

    public function test_production_build_stages_use_immutable_base_images(): void
    {
        $dockerfile = $this->read('Dockerfile');

        preg_match_all('/^FROM\s+(\S+)/m', $dockerfile, $images);

        self::assertCount(6, $images[1]);
        foreach ($images[1] as $image) {
            if ($image === 'vendor') {
                continue;
            }

            self::assertMatchesRegularExpression('/@sha256:[a-f0-9]{64}$/', $image);
        }

        self::assertStringContainsString(
            'apk upgrade --no-cache libcrypto3 libssl3',
            $dockerfile,
        );
    }

    public function test_production_compose_exposes_only_web_to_the_qualified_edge_network(): void
    {
        $compose = $this->read('docker-compose.production.yml');

        self::assertStringContainsString('traefik.http.routers.clinic-ecrf.rule', $compose);
        self::assertStringContainsString('traefik.http.services.clinic-ecrf.loadbalancer.server.port: "80"', $compose);
        self::assertStringContainsString('traefik.http.services.clinic-ecrf.loadbalancer.healthcheck.path: /api/operations/live', $compose);
        self::assertStringContainsString('condition: service_completed_successfully', $compose);
        self::assertStringNotContainsString("\n    ports:", $compose);
    }

    public function test_production_secrets_and_release_state_are_excluded_from_build_context_and_git(): void
    {
        $dockerignore = $this->read('.dockerignore');
        $gitignore = $this->read('.gitignore');

        self::assertStringContainsString('.env*', $dockerignore);
        self::assertStringContainsString('!.env.production.example', $dockerignore);
        self::assertStringContainsString('.deployed-*', $dockerignore);
        self::assertStringContainsString('/.deployed-app-image', $gitignore);
        self::assertStringContainsString('/.previous-web-image', $gitignore);
        self::assertStringContainsString('/.deployed-public-image', $gitignore);
        self::assertStringContainsString('/.previous-public-image', $gitignore);
    }

    public function test_sqlite_privacy_deadlines_do_not_require_the_new_floor_modifier(): void
    {
        $migration = $this->read('database/migrations/2026_07_13_000210_add_privacy_operations_spine.php');

        self::assertStringNotContainsString("'floor'", $migration);
        self::assertStringContainsString("'start of month', '+2 months', '-1 day'", $migration);
        self::assertStringContainsString("'start of month', '+4 months', '-1 day'", $migration);
    }

    public function test_postgresql_suite_uses_the_same_study_build_test_gate_as_sqlite(): void
    {
        $phpunit = $this->read('phpunit.xml');
        $postgres = $this->read('phpunit.pgsql.xml');
        $setting = '<env name="ECRF_REQUIRE_ACTIVE_STUDY_BUILD" value="false"/>';

        self::assertStringContainsString($setting, $phpunit);
        self::assertStringContainsString($setting, $postgres);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($this->root().'/'.$path);

        self::assertIsString($contents, "Unable to read deployment contract: {$path}");

        return $contents;
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
