<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SqliteAuditFunctionsTest extends TestCase
{
    public function test_hash_functions_exist_when_a_database_cache_opens_the_connection_during_boot(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite-specific trigger functions.');
        }

        $previous = Env::get('CACHE_STORE');
        $this->useCacheStore('database');

        try {
            $this->refreshApplication();

            $this->assertSame('database', config('cache.default'));
            $this->assertSame(
                hash('sha256', 'clinic'),
                DB::selectOne("select clinic_sha256('clinic') as value")->value,
            );
        } finally {
            $this->useCacheStore((string) $previous);
            $this->refreshApplication();
        }
    }

    public function test_the_application_boots_before_the_sqlite_file_exists(): void
    {
        $directory = sys_get_temp_dir().'/clinic-boot-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);

        try {
            // composer install and the image build run this without .env and without a database.
            $process = new Process([PHP_BINARY, 'artisan', 'package:discover'], base_path(), [
                'DB_CONNECTION' => 'sqlite', 'DB_URL' => '', 'DB_DATABASE' => $directory.'/missing.sqlite', 'CACHE_STORE' => 'database',
                'APP_PACKAGES_CACHE' => $directory.'/packages.php', 'APP_SERVICES_CACHE' => $directory.'/services.php',
            ]);
            $process->run();

            $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
            $this->assertFileExists($directory.'/packages.php');
            $this->assertFileDoesNotExist($directory.'/missing.sqlite');
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_hash_functions_return_after_a_reconnect(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'clinic-reconnect-');
        config(['database.connections.reconnect' => [...config('database.connections.sqlite'), 'driver' => 'sqlite', 'url' => null, 'database' => $path]]);

        try {
            foreach (range(1, 2) as $_) {
                $this->assertSame(hash('sha256', 'clinic'), DB::connection('reconnect')->selectOne("select clinic_sha256('clinic') as value")->value);
                DB::reconnect('reconnect');
            }
        } finally {
            DB::purge('reconnect');
            unlink($path);
        }
    }

    private function useCacheStore(string $store): void
    {
        putenv('CACHE_STORE='.$store);
        $_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = $store;
    }
}
