<?php

namespace App\Services\Media;

use Illuminate\Support\Str;
use RuntimeException;

class MediaCleanupLease
{
    /** @param resource $handle */
    private function __construct(private mixed $handle) {}

    public static function tryAcquire(string $candidateId): ?self
    {
        if (! Str::isUlid($candidateId)) {
            throw new RuntimeException('The media cleanup candidate identifier is invalid.');
        }

        $directory = rtrim((string) config('media.cleanup_lock_path'), DIRECTORY_SEPARATOR);
        if ($directory === '') {
            throw new RuntimeException('The private media cleanup lock path is not configured.');
        }

        if (is_link($directory)) {
            throw new RuntimeException('The private media cleanup lock directory must not be a symbolic link.');
        }

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The private media cleanup lock directory could not be created.');
        }
        @chmod($directory, 0700);

        $path = $directory.DIRECTORY_SEPARATOR.$candidateId.'.lock';
        if (is_link($path)) {
            throw new RuntimeException('The media cleanup lock path must not be a symbolic link.');
        }

        $handle = fopen($path, 'c+b');
        if (! is_resource($handle)) {
            throw new RuntimeException('The media cleanup lock could not be opened.');
        }

        @chmod($path, 0600);
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return new self($handle);
    }

    public function release(): void
    {
        if (! is_resource($this->handle)) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
