<?php

namespace App\Services\Media;

use App\Enums\MediaStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class MediaUsageService
{
    public function __construct(private readonly MediaFilesystemScanner $scanner) {}

    /** @return array<string, mixed> */
    public function report(int $limit): array
    {
        $limit = max(1, min(100, (int) config('media.cleanup.batch_size', 100), $limit));
        $ready = MediaStatus::READY->value;
        $retired = MediaStatus::RETIRED->value;

        $primaryTotals = DB::table('media_assets')
            ->selectRaw('status, COUNT(*) AS file_count, COALESCE(SUM(size_bytes), 0) AS bytes')
            ->groupBy('status')
            ->get()
            ->keyBy('status');
        $variantTotals = DB::table('media_asset_variants')
            ->selectRaw('status, COUNT(*) AS file_count, COALESCE(SUM(size_bytes), 0) AS bytes')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $registeredByCafe = $this->perCafeQuery()->orderByDesc('total_bytes')->orderBy('cafe_id')->limit($limit)->get();
        $pendingCleanup = DB::table('media_cleanup_candidates')
            ->whereIn('state', ['observed', 'failed', 'claimed'])
            ->sum('size_bytes');

        $totalCafes = DB::query()->fromSub($this->perCafeQuery(), 'media_usage_cafes')->count();

        $mediaDisk = (string) config('media.disk');
        $stagingDisk = (string) config('media.staging_disk');
        $mediaScan = $this->scanner->scan($mediaDisk, $limit);
        $stagingScan = $this->scanner->scan($stagingDisk, $limit);
        $mediaObservedBytes = array_sum(array_column($mediaScan['files'], 'size_bytes'));
        $sampledMediaKeys = array_column($mediaScan['files'], 'object_key');
        $registeredMediaKeys = $sampledMediaKeys === []
            ? collect()
            : DB::table('media_assets')->whereIn('object_key', $sampledMediaKeys)->pluck('object_key')
                ->merge(DB::table('media_asset_variants')->whereIn('object_key', $sampledMediaKeys)->pluck('object_key'))
                ->flip();
        $orphanFiles = array_filter(
            $mediaScan['files'],
            fn (array $file): bool => ! $file['symlink']
                && ! $registeredMediaKeys->has($file['object_key'])
                && $this->scanner->isManagedMediaKey($file['object_key']),
        );
        $orphanSampleBytes = array_sum(array_column($orphanFiles, 'size_bytes'));
        $stagingBytes = array_sum(array_column(array_filter($stagingScan['files'], fn (array $file): bool => ! $file['symlink']), 'size_bytes'));
        $stagingFileCount = count(array_filter($stagingScan['files'], fn (array $file): bool => ! $file['symlink']));

        $capacity = $mediaScan['capacity'];
        $warningThreshold = max(1, min(100, (int) config('media.capacity.warning_percent', 80)));
        $criticalThreshold = max($warningThreshold, min(100, (int) config('media.capacity.critical_percent', 90)));
        $capacityStatus = match (true) {
            ! $mediaScan['root_available'] => 'unknown',
            $capacity['used_percent'] === null => 'unknown',
            $capacity['used_percent'] >= $criticalThreshold => 'critical',
            $capacity['used_percent'] >= $warningThreshold => 'warning',
            default => 'normal',
        };

        $defaultQuota = config('media.quota.default_bytes');
        $defaultQuota = $defaultQuota === null || $defaultQuota === '' ? null : max(0, (int) $defaultQuota);
        $perCafeQuotas = (array) config('media.quota.per_cafe_bytes', []);
        $perCafe = $registeredByCafe->map(function (object $row) use ($defaultQuota, $perCafeQuotas): array {
            $cafeId = (string) $row->cafe_id;
            $quota = $perCafeQuotas[$cafeId] ?? $perCafeQuotas[(int) $cafeId] ?? $defaultQuota;

            return [
                'cafe_id' => (int) $row->cafe_id,
                'registered_bytes' => (int) $row->total_bytes,
                'file_count' => (int) $row->file_count,
                'configured_quota_bytes' => $quota === null ? null : max(0, (int) $quota),
                'quota_enforced' => false,
            ];
        })->all();

        return [
            'mode' => 'read-only',
            'registered_logical' => [
                'ready_primary_bytes' => (int) ($primaryTotals->get($ready)->bytes ?? 0),
                'ready_primary_files' => (int) ($primaryTotals->get($ready)->file_count ?? 0),
                'retired_primary_bytes' => (int) ($primaryTotals->get($retired)->bytes ?? 0),
                'retired_primary_files' => (int) ($primaryTotals->get($retired)->file_count ?? 0),
                'ready_variant_bytes' => (int) ($variantTotals->get($ready)->bytes ?? 0),
                'ready_variant_files' => (int) ($variantTotals->get($ready)->file_count ?? 0),
                'retired_variant_bytes' => (int) ($variantTotals->get($retired)->bytes ?? 0),
                'retired_variant_files' => (int) ($variantTotals->get($retired)->file_count ?? 0),
                'pending_cleanup_bytes' => (int) $pendingCleanup,
            ],
            'per_cafe_limit' => $limit,
            'per_cafe_total' => $totalCafes,
            'per_cafe_truncated' => $totalCafes > count($perCafe),
            'per_cafe' => $perCafe,
            'quota' => [
                'configured' => (bool) config('media.quota.enabled', false),
                'enforced' => false,
                'default_bytes' => $defaultQuota,
                'per_cafe_overrides' => count($perCafeQuotas),
            ],
            'bounded_physical_scan' => [
                'limit_per_disk' => $limit,
                'media_disk' => $mediaDisk,
                'media_files_sampled' => count($mediaScan['files']),
                'media_sampled_bytes' => $mediaObservedBytes,
                'media_scan_complete' => ! $mediaScan['truncated'] && $mediaScan['error'] === null,
                'unregistered_managed_orphan_files_sampled' => count($orphanFiles),
                'unregistered_managed_orphan_bytes_sampled' => $orphanSampleBytes,
                'staging_disk' => $stagingDisk,
                'staging_files_sampled' => $stagingFileCount,
                'staging_sampled_bytes' => $stagingBytes,
                'staging_scan_complete' => ! $stagingScan['truncated'] && $stagingScan['error'] === null,
            ],
            'capacity' => [
                'media_disk_total_bytes' => $capacity['total_bytes'],
                'media_disk_free_bytes' => $capacity['free_bytes'],
                'media_disk_used_percent' => $capacity['used_percent'],
                'available_inodes' => $capacity['available_inodes'],
                'warning_threshold_percent' => $warningThreshold,
                'critical_threshold_percent' => $criticalThreshold,
                'status' => $capacityStatus,
                'filesystem_scope_note' => 'Disk capacity may be shared with the host, container, or mounted volume; it is not reserved for CafeFinder.',
            ],
            'limitations' => [
                'registered bytes are logical database totals and may differ from physical usage',
                'filesystem sample bytes are bounded and are not a complete disk usage measurement when a scan is truncated',
                'unregistered orphan counts and bytes only cover the bounded filesystem sample',
                'inode availability is unavailable in this PHP runtime',
                'staging-lock files are not included in media file counts',
                'cleanup coordination lock files are local metadata and are not included in media usage totals',
            ],
        ];
    }

    private function perCafeQuery(): Builder
    {
        $primary = DB::table('media_assets')
            ->selectRaw('cafe_id, status, SUM(size_bytes) AS bytes, COUNT(*) AS files')
            ->groupBy('cafe_id', 'status');
        $variants = DB::table('media_asset_variants')
            ->selectRaw('cafe_id, status, SUM(size_bytes) AS bytes, COUNT(*) AS files')
            ->groupBy('cafe_id', 'status');
        $combined = $primary->unionAll($variants);

        return DB::query()
            ->fromSub($combined, 'media_usage')
            ->selectRaw('cafe_id, SUM(bytes) AS total_bytes, SUM(files) AS file_count')
            ->groupBy('cafe_id');
    }
}
