<?php

namespace Tests\Unit;

use App\Services\Operations\BackupScratchSpace;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class BackupScratchSpaceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/clinic-scratch-test-'.bin2hex(random_bytes(8)));
        mkdir($this->root, 0700, true);
        config([
            'operations.backup.scratch.root' => $this->root,
            'operations.backup.scratch.require_memory_backed' => false,
            'operations.backup.scratch.stale_after_seconds' => 300,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_allocate_removes_stale_scratch_and_cleanup_is_root_bounded(): void
    {
        $stale = $this->root.'/clinic-create-stale';
        mkdir($stale, 0700);
        touch($stale, time() - 600);

        $service = app(BackupScratchSpace::class);
        $allocated = $service->allocate('create');

        $this->assertDirectoryDoesNotExist($stale);
        $this->assertDirectoryExists($allocated);
        $service->cleanup($allocated);
        $this->assertDirectoryDoesNotExist($allocated);
    }

    public function test_plaintext_scratch_fails_closed_when_regular_disk_is_not_memory_backed(): void
    {
        config(['operations.backup.scratch.require_memory_backed' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tmpfs or ramfs');
        app(BackupScratchSpace::class)->assertReady();
    }
}
