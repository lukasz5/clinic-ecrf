<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\File;
use RuntimeException;

class BackupScratchSpace
{
    public function assertReady(): void
    {
        $root = $this->root();
        if (! is_dir($root) || ! is_writable($root)) {
            throw new RuntimeException('Backup scratch root must be a pre-mounted writable directory.');
        }
        if ((bool) config('operations.backup.scratch.require_memory_backed', true)
            && ! $this->isMemoryBacked($root)) {
            throw new RuntimeException('Backup plaintext scratch must be mounted on tmpfs or ramfs.');
        }
    }

    public function allocate(string $purpose): string
    {
        $this->assertReady();
        $this->cleanupStale();
        $normalized = preg_replace('/[^a-z0-9-]/', '-', strtolower($purpose)) ?: 'operation';
        $path = $this->root().DIRECTORY_SEPARATOR.'clinic-'.$normalized.'-'.bin2hex(random_bytes(12));
        if (! mkdir($path, 0700) || ! is_dir($path)) {
            throw new RuntimeException('Could not allocate memory-backed backup scratch space.');
        }

        return $path;
    }

    public function cleanup(?string $path): void
    {
        if (! is_string($path) || $path === '') {
            return;
        }
        $root = realpath($this->root());
        $candidate = realpath($path);
        if ($root !== false && $candidate !== false
            && str_starts_with($candidate.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)
            && str_starts_with(basename($candidate), 'clinic-')) {
            File::deleteDirectory($candidate);
        }
    }

    private function cleanupStale(): void
    {
        $cutoff = time() - max(300, (int) config('operations.backup.scratch.stale_after_seconds', 3600));
        foreach (File::directories($this->root()) as $directory) {
            if (str_starts_with(basename($directory), 'clinic-')
                && filemtime($directory) !== false
                && filemtime($directory) < $cutoff) {
                File::deleteDirectory($directory);
            }
        }
    }

    private function root(): string
    {
        $root = rtrim((string) config('operations.backup.scratch.root'), DIRECTORY_SEPARATOR);
        if ($root === '' || ! str_starts_with($root, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Backup scratch root must be an absolute path.');
        }

        return $root;
    }

    private function isMemoryBacked(string $root): bool
    {
        $mounts = @file('/proc/mounts', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! is_array($mounts)) {
            return false;
        }
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return false;
        }
        $bestMount = '';
        $bestType = '';
        foreach ($mounts as $line) {
            $parts = preg_split('/\s+/', $line);
            if (! is_array($parts) || count($parts) < 3) {
                continue;
            }
            $mount = str_replace(['\\040', '\\011'], [' ', "\t"], $parts[1]);
            if (($realRoot === $mount || str_starts_with($realRoot.DIRECTORY_SEPARATOR, rtrim($mount, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR))
                && strlen($mount) > strlen($bestMount)) {
                $bestMount = $mount;
                $bestType = $parts[2];
            }
        }

        return in_array($bestType, ['tmpfs', 'ramfs'], true);
    }
}
