<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

class MediaFilesystemScanner
{
    /** @return array{disk: string, supported: bool, root_available: bool, files: list<array{object_key: string, size_bytes: int, last_modified: int, symlink: bool}>, scanned_entries: int, truncated: bool, symlink_count: int, error: ?string, capacity: array{total_bytes: ?int, free_bytes: ?int, used_percent: ?float, available_inodes: ?int}} */
    public function scan(string $diskName, int $limit, int $offset = 0): array
    {
        $offset = max(0, $offset);
        $diskConfiguration = config('filesystems.disks.'.$diskName);
        if (! is_array($diskConfiguration) || ($diskConfiguration['driver'] ?? null) !== 'local') {
            return $this->emptyScan($diskName, supported: false, error: 'unsupported_disk');
        }

        try {
            $disk = Storage::disk($diskName);
            $configuredRoot = $disk->path('');
        } catch (Throwable $exception) {
            return $this->emptyScan($diskName, supported: false, error: $exception::class);
        }

        $root = realpath($configuredRoot);
        if ($root === false || ! is_dir($root)) {
            return $this->emptyScan($diskName, supported: true, error: null);
        }

        $files = [];
        $scannedEntries = 0;
        $filesSeen = 0;
        $symlinkCount = 0;
        $maximumEntries = max($limit * 20, $offset + $limit);
        $truncated = false;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($iterator as $entry) {
                if (! $entry instanceof SplFileInfo) {
                    continue;
                }

                $scannedEntries++;
                if ($scannedEntries > $maximumEntries) {
                    $truncated = true;
                    break;
                }

                if (! $entry->isLink() && ! $entry->isFile()) {
                    continue;
                }

                $filesSeen++;
                if ($filesSeen <= $offset) {
                    continue;
                }

                $objectKey = $this->relativeKey($root, $entry->getPathname());
                if ($entry->isLink()) {
                    $symlinkCount++;
                    $files[] = [
                        'object_key' => $objectKey,
                        'size_bytes' => 0,
                        'last_modified' => 0,
                        'symlink' => true,
                    ];
                } elseif ($entry->isFile()) {
                    $realPath = $entry->getRealPath();
                    if ($realPath === false || ! $this->isWithinRoot($realPath, $root)) {
                        $symlinkCount++;
                        $files[] = [
                            'object_key' => $objectKey,
                            'size_bytes' => 0,
                            'last_modified' => 0,
                            'symlink' => true,
                        ];
                    } else {
                        $files[] = [
                            'object_key' => $objectKey,
                            'size_bytes' => max(0, (int) $entry->getSize()),
                            'last_modified' => max(0, (int) $entry->getMTime()),
                            'symlink' => false,
                        ];
                    }
                }

                if (count($files) >= $limit) {
                    $truncated = true;
                    break;
                }
            }
        } catch (Throwable $exception) {
            return [
                ...$this->emptyScan($diskName, supported: true, error: $exception::class),
                'root_available' => true,
                'scanned_entries' => $scannedEntries,
                'symlink_count' => $symlinkCount,
            ];
        }

        return [
            'disk' => $diskName,
            'supported' => true,
            'root_available' => true,
            'files' => $files,
            'scanned_entries' => $scannedEntries,
            'files_seen' => $filesSeen,
            'next_offset' => $truncated ? ($files === [] ? $filesSeen : $offset + count($files)) : null,
            'truncated' => $truncated,
            'symlink_count' => $symlinkCount,
            'error' => null,
            'capacity' => $this->capacity($root),
        ];
    }

    /** @return array{status: 'available'|'missing'|'unsafe', size_bytes: ?int, last_modified: ?int} */
    public function inspect(string $diskName, string $objectKey): array
    {
        if (! $this->isSafeRelativeKey($objectKey)) {
            return ['status' => 'unsafe', 'size_bytes' => null, 'last_modified' => null];
        }

        $diskConfiguration = config('filesystems.disks.'.$diskName);
        if (! is_array($diskConfiguration) || ($diskConfiguration['driver'] ?? null) !== 'local') {
            return ['status' => 'unsafe', 'size_bytes' => null, 'last_modified' => null];
        }

        try {
            $disk = Storage::disk($diskName);
            $configuredRoot = $disk->path('');
        } catch (Throwable) {
            return ['status' => 'unsafe', 'size_bytes' => null, 'last_modified' => null];
        }

        $root = realpath($configuredRoot);
        if ($root === false || ! is_dir($root)) {
            return ['status' => 'missing', 'size_bytes' => null, 'last_modified' => null];
        }

        $path = $root;
        $segments = explode('/', $objectKey);
        foreach ($segments as $index => $segment) {
            $path .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($path)) {
                return ['status' => 'unsafe', 'size_bytes' => null, 'last_modified' => null];
            }

            if (! file_exists($path) && ! is_dir($path)) {
                return ['status' => 'missing', 'size_bytes' => null, 'last_modified' => null];
            }

            if ($index < count($segments) - 1 && ! is_dir($path)) {
                return ['status' => 'unsafe', 'size_bytes' => null, 'last_modified' => null];
            }
        }

        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath) || ! $this->isWithinRoot($realPath, $root)) {
            return ['status' => 'unsafe', 'size_bytes' => null, 'last_modified' => null];
        }

        return [
            'status' => 'available',
            'size_bytes' => max(0, (int) filesize($realPath)),
            'last_modified' => max(0, (int) filemtime($realPath)),
        ];
    }

    /** @return array{deleted: bool, size_bytes: int, reason: ?string} */
    public function delete(string $diskName, string $objectKey): array
    {
        $file = $this->inspect($diskName, $objectKey);
        if ($file['status'] !== 'available') {
            return [
                'deleted' => false,
                'size_bytes' => (int) ($file['size_bytes'] ?? 0),
                'reason' => $file['status'],
            ];
        }

        try {
            $deleted = Storage::disk($diskName)->delete($objectKey);
        } catch (Throwable $exception) {
            return [
                'deleted' => false,
                'size_bytes' => (int) $file['size_bytes'],
                'reason' => $exception::class,
            ];
        }

        if (! $deleted) {
            return [
                'deleted' => false,
                'size_bytes' => (int) $file['size_bytes'],
                'reason' => 'filesystem_delete_failed',
            ];
        }

        $after = $this->inspect($diskName, $objectKey);
        if ($after['status'] !== 'missing') {
            return [
                'deleted' => false,
                'size_bytes' => (int) $file['size_bytes'],
                'reason' => 'delete_result_unverified',
            ];
        }

        return [
            'deleted' => true,
            'size_bytes' => (int) $file['size_bytes'],
            'reason' => null,
        ];
    }

    public function isManagedMediaKey(string $objectKey): bool
    {
        if (! preg_match('#^cafes/([0-9]+)/(profile|promotions|menus)/([0-9A-HJKMNP-TV-Z]{26})(?:/(thumbnail|standard))?\.webp$#', $objectKey, $matches)) {
            return false;
        }

        return Str::isUlid($matches[3]);
    }

    /** @return array{operation_id: string, variant: string}|null */
    public function stagingObject(string $objectKey): ?array
    {
        if (! preg_match('#^processed/([0-9A-HJKMNP-TV-Z]{26})-(primary|thumbnail|standard)\.webp$#', $objectKey, $matches)
            || ! Str::isUlid($matches[1])) {
            return null;
        }

        return [
            'operation_id' => $matches[1],
            'variant' => $matches[2],
        ];
    }

    public function isSafeRelativeKey(string $objectKey): bool
    {
        if ($objectKey === '' || str_starts_with($objectKey, '/') || str_contains($objectKey, '\\') || str_contains($objectKey, "\0")) {
            return false;
        }

        foreach (explode('/', $objectKey) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function relativeKey(string $root, string $path): string
    {
        $relativePath = substr($path, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1);

        return str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
    }

    private function isWithinRoot(string $path, string $root): bool
    {
        $prefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return $path === $root || str_starts_with($path, $prefix);
    }

    /** @return array{total_bytes: ?int, free_bytes: ?int, used_percent: ?float, available_inodes: ?int} */
    private function capacity(string $root): array
    {
        $total = @disk_total_space($root);
        $free = @disk_free_space($root);
        $totalBytes = is_float($total) || is_int($total) ? max(0, (int) $total) : null;
        $freeBytes = is_float($free) || is_int($free) ? max(0, (int) $free) : null;

        return [
            'total_bytes' => $totalBytes,
            'free_bytes' => $freeBytes,
            'used_percent' => $totalBytes !== null && $totalBytes > 0 && $freeBytes !== null
                ? round((($totalBytes - $freeBytes) / $totalBytes) * 100, 2)
                : null,
            'available_inodes' => function_exists('statvfs') ? null : null,
        ];
    }

    private function emptyScan(string $diskName, bool $supported, ?string $error): array
    {
        return [
            'disk' => $diskName,
            'supported' => $supported,
            'root_available' => false,
            'files' => [],
            'scanned_entries' => 0,
            'files_seen' => 0,
            'next_offset' => null,
            'truncated' => false,
            'symlink_count' => 0,
            'error' => $error,
            'capacity' => [
                'total_bytes' => null,
                'free_bytes' => null,
                'used_percent' => null,
                'available_inodes' => null,
            ],
        ];
    }
}
