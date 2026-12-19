<?php

namespace App\Services\Media;

use Illuminate\Support\Str;
use RuntimeException;

class MediaStagingLease
{
    /** @param resource $handle */
    private function __construct(private mixed $handle, private readonly string $path) {}

    public static function acquire(string $operationId): self
    {
        $path = self::pathFor($operationId);
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The private media staging lock directory could not be created.');
        }

        $handle = fopen($path, 'c+b');
        if (! is_resource($handle)) {
            throw new RuntimeException('The private media staging lock could not be opened.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('A media staging operation with this identifier is already active.');
        }

        @chmod($path, 0600);
        ftruncate($handle, 0);
        fwrite($handle, getmypid().' '.gethostname().' '.now()->toIso8601String());
        fflush($handle);

        return new self($handle, $path);
    }

    public static function tryAcquire(string $operationId): ?self
    {
        $path = self::pathFor($operationId);
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The private media staging lock directory could not be created.');
        }

        $handle = fopen($path, 'c+b');
        if (! is_resource($handle)) {
            throw new RuntimeException('The private media staging lock could not be opened.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return new self($handle, $path);
    }

    public static function isActive(string $operationId): bool
    {
        $path = self::pathFor($operationId);
        if (! is_file($path) || is_link($path)) {
            return false;
        }

        $handle = fopen($path, 'c+b');
        if (! is_resource($handle)) {
            return true;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return true;
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        return false;
    }

    public function release(bool $removeLockFile = false): void
    {
        if (! is_resource($this->handle)) {
            return;
        }

        if ($removeLockFile && is_file($this->path) && ! is_link($this->path)) {
            @unlink($this->path);
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }

    private static function pathFor(string $operationId): string
    {
        if (! Str::isUlid($operationId)) {
            throw new RuntimeException('The media staging operation identifier is invalid.');
        }

        return rtrim((string) config('media.staging_lock_path'), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.$operationId.'.lock';
    }
}
