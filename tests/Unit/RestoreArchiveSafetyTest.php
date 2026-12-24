<?php

namespace Tests\Unit;

use App\Console\Commands\RestoreOperationalBackup;
use Illuminate\Support\Facades\File;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RestoreArchiveSafetyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/clinic-restore-archive-test-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/app', 0700, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_restore_rejects_a_tar_containing_a_symbolic_link(): void
    {
        $tar = (new ExecutableFinder)->find('tar');
        if ($tar === null) {
            $this->markTestSkipped('tar executable is required for archive safety evidence.');
        }
        file_put_contents($this->root.'/app/record.txt', 'clinical-record');
        if (! symlink('/tmp', $this->root.'/app/escape-link')) {
            $this->markTestSkipped('Symbolic links are unavailable in this test environment.');
        }
        $archive = $this->root.'/malicious.tar.gz';
        $process = new Process([$tar, '-czf', $archive, '-C', $this->root, 'app']);
        $process->mustRun();

        $method = new ReflectionMethod(RestoreOperationalBackup::class, 'validateTarEntries');
        $method->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('forbidden entry type');
        $method->invoke(new RestoreOperationalBackup, $tar, $archive);
    }
}
