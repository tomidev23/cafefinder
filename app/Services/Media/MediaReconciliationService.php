<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MediaReconciliationService
{
    public function __construct(
        private readonly MediaFilesystemScanner $scanner,
    ) {}

    /** @return array<string, mixed> */
    public function reconcile(
        int $limit,
        bool $recordObservations = false,
        int $assetOffset = 0,
        int $mediaOffset = 0,
        int $stagingOffset = 0,
        int $variantOffset = 0,
    ): array {
        $limit = max(1, min(100, (int) config('media.cleanup.batch_size', 100), $limit));
        $assetOffset = max(0, min(100_000, $assetOffset));
        $mediaOffset = max(0, min(100_000, $mediaOffset));
        $stagingOffset = max(0, min(100_000, $stagingOffset));
        $variantOffset = max(0, min(100_000, $variantOffset));
        $mediaDisk = (string) config('media.disk');
        $stagingDisk = (string) config('media.staging_disk');
        $now = now();
        $retiredRetentionDays = max(1, (int) config('media.cleanup.retired_retention_days', 30));
        $orphanGraceDays = max(1, (int) config('media.cleanup.orphan_grace_days', 7));
        $stagingRetentionHours = max(1, (int) config('media.cleanup.staging_retention_hours', 24));

        $report = [
            'mode' => $recordObservations ? 'record-observations' : 'read-only',
            'limit' => $limit,
            'truncated' => false,
            'next_cursors' => [
                'asset_offset' => null,
                'media_offset' => null,
                'staging_offset' => null,
                'variant_offset' => null,
            ],
            'counts' => [
                'active_references_available' => 0,
                'active_references_missing' => 0,
                'retired_files_available' => 0,
                'retired_files_missing' => 0,
                'unreferenced_ready_assets' => 0,
                'missing_variants' => 0,
                'invalid_variants' => 0,
                'filesystem_orphans' => 0,
                'abandoned_staging' => 0,
                'inflight_staging' => 0,
                'unexpected_disks_or_keys' => 0,
                'unsafe_symlinks' => 0,
                'metadata_mismatches' => 0,
                'candidates_recorded' => 0,
            ],
            'items' => [],
            'filesystem' => [],
        ];

        $assetRows = MediaAsset::query()
            ->orderBy('id')
            ->offset($assetOffset)
            ->limit($limit + 1)
            ->get([
                'id', 'cafe_id', 'purpose', 'disk', 'object_key', 'mime_type', 'size_bytes', 'width', 'height', 'status', 'retired_at',
            ]);
        if ($assetRows->count() > $limit) {
            $assetRows = $assetRows->take($limit);
            $report['truncated'] = true;
            $report['next_cursors']['asset_offset'] = $assetOffset + $limit;
        }

        $assetIds = $assetRows->modelKeys();
        $assetIdsByReference = $this->currentReferenceIds($assetIds);
        $referencedAssetIds = collect($assetIdsByReference)->flatten()->map(fn ($id): string => (string) $id)->flip();
        $assetsById = $assetRows->keyBy(fn (MediaAsset $asset): string => (string) $asset->getKey());

        $variantLimit = $limit * 2;
        $variantRows = $assetIds === []
            ? collect()
            : MediaAssetVariant::query()
                ->whereIn('media_asset_id', $assetIds)
                ->orderBy('id')
                ->offset($variantOffset)
                ->limit($variantLimit + 1)
                ->get([
                    'id', 'cafe_id', 'media_asset_id', 'variant_type', 'disk', 'object_key', 'mime_type',
                    'size_bytes', 'width', 'height', 'status',
                ]);
        if ($variantRows->count() > $variantLimit) {
            $variantRows = $variantRows->take($variantLimit);
            $report['truncated'] = true;
            $report['next_cursors']['variant_offset'] = $variantOffset + $variantLimit;
        }

        $knownObjectKeys = [];
        foreach ($assetRows as $asset) {
            $isReferenced = $referencedAssetIds->has((string) $asset->getKey());
            $expectedKey = $this->expectedAssetKey($asset);
            $isExpectedDisk = $asset->disk === $mediaDisk;
            if ($expectedKey === null || $asset->object_key !== $expectedKey || ! $this->scanner->isManagedMediaKey($asset->object_key) || ! $isExpectedDisk) {
                $report['counts']['unexpected_disks_or_keys']++;
                $this->addItem($report, 'registry_object_invalid', $asset->disk, $asset->object_key, [
                    'cafe_id' => (int) $asset->cafe_id,
                    'media_asset_id' => (string) $asset->getKey(),
                    'reason' => ! $isExpectedDisk ? 'unexpected_disk' : 'unexpected_object_key',
                ]);

                continue;
            }

            $knownObjectKeys[$asset->disk.'|'.$asset->object_key] = true;
            $file = $this->scanner->inspect($asset->disk, $asset->object_key);
            $isReady = $asset->status === MediaStatus::READY;
            $isRetired = $asset->status === MediaStatus::RETIRED;

            if ($isReady && $isReferenced) {
                $report['counts'][$file['status'] === 'available' ? 'active_references_available' : 'active_references_missing']++;
                if ($file['status'] !== 'available') {
                    $this->addItem($report, 'active_file_missing', $asset->disk, $asset->object_key, [
                        'cafe_id' => (int) $asset->cafe_id,
                        'media_asset_id' => (string) $asset->getKey(),
                        'reason' => $file['status'],
                    ]);
                }
            } elseif ($isReady) {
                $report['counts']['unreferenced_ready_assets']++;
                $this->addItem($report, 'ready_asset_without_current_reference', $asset->disk, $asset->object_key, [
                    'cafe_id' => (int) $asset->cafe_id,
                    'media_asset_id' => (string) $asset->getKey(),
                    'reason' => $file['status'],
                ]);
                if ($recordObservations) {
                    $candidate = $this->recordCandidate(
                        disk: $asset->disk,
                        objectKey: $asset->object_key,
                        kind: 'unreferenced_ready',
                        cafeId: (int) $asset->cafe_id,
                        mediaAssetId: (string) $asset->getKey(),
                        mediaAssetVariantId: null,
                        stagingOperationId: null,
                        sizeBytes: $file['status'] === 'available' ? (int) $file['size_bytes'] : (int) $asset->size_bytes,
                        firstSeenAt: $now,
                        eligibleAfter: $now->copy()->addDays($orphanGraceDays),
                    );
                    if ($candidate !== null) {
                        $report['counts']['candidates_recorded']++;
                    }
                }
            } elseif ($isRetired) {
                if ($isReferenced) {
                    $report['counts'][$file['status'] === 'available' ? 'active_references_available' : 'active_references_missing']++;
                    if ($file['status'] !== 'available') {
                        $this->addItem($report, 'active_file_missing', $asset->disk, $asset->object_key, [
                            'cafe_id' => (int) $asset->cafe_id,
                            'media_asset_id' => (string) $asset->getKey(),
                            'reason' => $file['status'],
                        ]);
                    }

                    $this->addItem($report, 'retired_asset_still_referenced', $asset->disk, $asset->object_key, [
                        'cafe_id' => (int) $asset->cafe_id,
                        'media_asset_id' => (string) $asset->getKey(),
                        'reason' => 'lifecycle_reference_mismatch',
                    ]);
                }

                $report['counts'][$file['status'] === 'available' ? 'retired_files_available' : 'retired_files_missing']++;
                if ($recordObservations && $asset->retired_at !== null) {
                    $candidate = $this->recordCandidate(
                        disk: $asset->disk,
                        objectKey: $asset->object_key,
                        kind: 'retired_primary',
                        cafeId: (int) $asset->cafe_id,
                        mediaAssetId: (string) $asset->getKey(),
                        mediaAssetVariantId: null,
                        stagingOperationId: null,
                        sizeBytes: $file['status'] === 'available' ? (int) $file['size_bytes'] : (int) $asset->size_bytes,
                        firstSeenAt: $asset->retired_at,
                        eligibleAfter: $asset->retired_at->copy()->addDays($retiredRetentionDays),
                        rearmTerminal: $file['status'] === 'available',
                    );
                    if ($candidate !== null) {
                        $report['counts']['candidates_recorded']++;
                    }
                }
            }

            $assetMismatchFields = [];
            if ($file['status'] === 'available' && (int) $file['size_bytes'] !== (int) $asset->size_bytes) {
                $assetMismatchFields[] = 'size_bytes';
            }
            if ($asset->mime_type !== 'image/webp') {
                $assetMismatchFields[] = 'mime_type';
            }
            if ((int) $asset->width < 1 || (int) $asset->height < 1) {
                $assetMismatchFields[] = 'dimensions';
            }
            if ($assetMismatchFields !== []) {
                $report['counts']['metadata_mismatches']++;
                $this->addItem($report, 'media_metadata_mismatch', $asset->disk, $asset->object_key, [
                    'cafe_id' => (int) $asset->cafe_id,
                    'media_asset_id' => (string) $asset->getKey(),
                    'fields' => $assetMismatchFields,
                    'physical_bytes' => $file['size_bytes'],
                    'registered_bytes' => (int) $asset->size_bytes,
                ]);
            }
        }

        $allowedVariantTypes = [];
        foreach (MediaPurpose::cases() as $purpose) {
            $allowedVariantTypes[$purpose->value] = array_keys((array) config('media.'.$purpose->configurationKey().'.variants', []));
        }

        foreach ($variantRows as $variant) {
            $asset = $assetsById->get((string) $variant->media_asset_id);
            if (! $asset instanceof MediaAsset
                || (string) $variant->cafe_id !== (string) $asset->cafe_id
                || ! in_array($variant->variant_type, $allowedVariantTypes[$asset->purpose->value] ?? [], true)
                || $variant->disk !== $asset->disk
                || $variant->object_key !== $this->expectedVariantKey($asset, $variant->variant_type)) {
                $report['counts']['invalid_variants']++;
                $this->addItem($report, 'invalid_variant_relationship', $variant->disk, $variant->object_key, [
                    'cafe_id' => (int) $variant->cafe_id,
                    'media_asset_id' => (string) $variant->media_asset_id,
                    'media_asset_variant_id' => (string) $variant->getKey(),
                    'reason' => 'tenant_purpose_disk_or_key_mismatch',
                ]);

                continue;
            }

            $knownObjectKeys[$variant->disk.'|'.$variant->object_key] = true;
            $file = $this->scanner->inspect($variant->disk, $variant->object_key);
            $assetIsRetired = $asset->status === MediaStatus::RETIRED;
            if ($file['status'] !== 'available') {
                $report['counts']['missing_variants']++;
                $this->addItem($report, 'variant_file_missing', $variant->disk, $variant->object_key, [
                    'cafe_id' => (int) $variant->cafe_id,
                    'media_asset_id' => (string) $variant->media_asset_id,
                    'media_asset_variant_id' => (string) $variant->getKey(),
                ]);
            } elseif ((int) $file['size_bytes'] !== (int) $variant->size_bytes
                || $variant->mime_type !== 'image/webp'
                || (int) $variant->width < 1
                || (int) $variant->height < 1) {
                $report['counts']['metadata_mismatches']++;
                $mismatchFields = [];
                if ((int) $file['size_bytes'] !== (int) $variant->size_bytes) {
                    $mismatchFields[] = 'size_bytes';
                }
                if ($variant->mime_type !== 'image/webp') {
                    $mismatchFields[] = 'mime_type';
                }
                if ((int) $variant->width < 1 || (int) $variant->height < 1) {
                    $mismatchFields[] = 'dimensions';
                }
                $this->addItem($report, 'variant_metadata_mismatch', $variant->disk, $variant->object_key, [
                    'cafe_id' => (int) $variant->cafe_id,
                    'media_asset_id' => (string) $variant->media_asset_id,
                    'media_asset_variant_id' => (string) $variant->getKey(),
                    'fields' => $mismatchFields,
                    'registered_bytes' => (int) $variant->size_bytes,
                    'physical_bytes' => (int) $file['size_bytes'],
                ]);
            }

            if ($assetIsRetired && $variant->status !== MediaStatus::RETIRED) {
                $report['counts']['invalid_variants']++;
                $this->addItem($report, 'variant_lifecycle_mismatch', $variant->disk, $variant->object_key, [
                    'cafe_id' => (int) $variant->cafe_id,
                    'media_asset_id' => (string) $variant->media_asset_id,
                    'media_asset_variant_id' => (string) $variant->getKey(),
                ]);
            }

            if ($recordObservations && $assetIsRetired && $asset->retired_at !== null && $variant->status === MediaStatus::RETIRED) {
                $candidate = $this->recordCandidate(
                    disk: $variant->disk,
                    objectKey: $variant->object_key,
                    kind: 'retired_variant',
                    cafeId: (int) $variant->cafe_id,
                    mediaAssetId: (string) $variant->media_asset_id,
                    mediaAssetVariantId: (string) $variant->getKey(),
                    stagingOperationId: null,
                    sizeBytes: $file['status'] === 'available' ? (int) $file['size_bytes'] : (int) $variant->size_bytes,
                    firstSeenAt: $asset->retired_at,
                    eligibleAfter: $asset->retired_at->copy()->addDays($retiredRetentionDays),
                    rearmTerminal: $file['status'] === 'available',
                );
                if ($candidate !== null) {
                    $report['counts']['candidates_recorded']++;
                }
            }
        }

        $invalidVariantRows = DB::table('media_asset_variants as variants')
            ->leftJoin('media_assets', 'media_assets.id', '=', 'variants.media_asset_id')
            ->where(function ($query): void {
                $query->whereNull('media_assets.id')
                    ->orWhereColumn('variants.cafe_id', '<>', 'media_assets.cafe_id');
            })
            ->limit($limit + 1)
            ->get(['variants.id', 'variants.cafe_id', 'variants.media_asset_id', 'variants.disk', 'variants.object_key']);
        if ($invalidVariantRows->count() > $limit) {
            $invalidVariantRows = $invalidVariantRows->take($limit);
            $report['truncated'] = true;
        }
        foreach ($invalidVariantRows as $variant) {
            $report['counts']['invalid_variants']++;
            $this->addItem($report, 'invalid_variant_relationship', $variant->disk, $variant->object_key, [
                'cafe_id' => (int) $variant->cafe_id,
                'media_asset_id' => (string) $variant->media_asset_id,
                'media_asset_variant_id' => (string) $variant->id,
                'reason' => 'parent_missing_or_tenant_mismatch',
            ]);
        }

        $mediaScan = $this->scanner->scan($mediaDisk, $limit, $mediaOffset);
        $stagingScan = $this->scanner->scan($stagingDisk, $limit, $stagingOffset);
        $report['next_cursors']['media_offset'] = $mediaScan['next_offset'];
        $report['next_cursors']['staging_offset'] = $stagingScan['next_offset'];
        $report['filesystem'] = [
            'media' => $this->scanSummary($mediaScan),
            'staging' => $this->scanSummary($stagingScan),
        ];
        $report['truncated'] = $report['truncated'] || $mediaScan['truncated'] || $stagingScan['truncated'];

        $scannedMediaKeys = array_column($mediaScan['files'], 'object_key');
        $registeredMediaKeys = $this->registeredKeysForDisk($mediaDisk, $scannedMediaKeys);
        foreach ($mediaScan['files'] as $file) {
            if ($file['symlink']) {
                $report['counts']['unsafe_symlinks']++;
                $this->addItem($report, 'unsafe_symlink', $mediaDisk, $file['object_key'], ['reason' => 'symlink_not_followed']);

                continue;
            }

            $key = $mediaDisk.'|'.$file['object_key'];
            if (isset($knownObjectKeys[$key]) || isset($registeredMediaKeys['same_disk'][$file['object_key']])) {
                continue;
            }

            if (isset($registeredMediaKeys['other_disk'][$file['object_key']])) {
                $report['counts']['unexpected_disks_or_keys']++;
                $this->addItem($report, 'registered_key_on_unexpected_disk', $mediaDisk, $file['object_key'], ['reason' => 'registry_uses_another_disk']);

                continue;
            }

            if ($this->scanner->isManagedMediaKey($file['object_key'])) {
                $report['counts']['filesystem_orphans']++;
                $cafeId = $this->cafeIdFromManagedKey($file['object_key']);
                $candidate = $recordObservations
                    ? $this->recordCandidate(
                        disk: $mediaDisk,
                        objectKey: $file['object_key'],
                        kind: 'orphan',
                        cafeId: $cafeId,
                        mediaAssetId: null,
                        mediaAssetVariantId: null,
                        stagingOperationId: null,
                        sizeBytes: (int) $file['size_bytes'],
                        firstSeenAt: $now,
                        eligibleAfter: $now->copy()->addDays($orphanGraceDays),
                        rearmTerminal: true,
                    )
                    : null;
                $this->addItem($report, 'unregistered_managed_object', $mediaDisk, $file['object_key'], [
                    'cafe_id' => $cafeId,
                    'first_seen_at' => $candidate['first_seen_at'] ?? null,
                    'eligible_after' => $candidate['eligible_after'] ?? null,
                ]);
                if ($recordObservations && $candidate !== null) {
                    $report['counts']['candidates_recorded']++;
                }
            } else {
                $report['counts']['unexpected_disks_or_keys']++;
                $this->addItem($report, 'unexpected_filesystem_key', $mediaDisk, $file['object_key'], ['reason' => 'outside_managed_namespace']);
            }
        }

        $stagingKeys = array_column($stagingScan['files'], 'object_key');
        $knownStagingKeys = $this->registeredKeysForDisk($stagingDisk, $stagingKeys);
        foreach ($stagingScan['files'] as $file) {
            if ($file['symlink']) {
                $report['counts']['unsafe_symlinks']++;
                $this->addItem($report, 'unsafe_symlink', $stagingDisk, $file['object_key'], ['reason' => 'symlink_not_followed']);

                continue;
            }

            if (isset($knownStagingKeys['same_disk'][$file['object_key']])) {
                $report['counts']['unexpected_disks_or_keys']++;
                $this->addItem($report, 'staging_key_referenced_by_registry', $stagingDisk, $file['object_key'], ['reason' => 'staging_must_not_be_registered']);

                continue;
            }

            $stagingObject = $this->scanner->stagingObject($file['object_key']);
            if ($stagingObject === null) {
                $report['counts']['unexpected_disks_or_keys']++;
                $this->addItem($report, 'unexpected_staging_key', $stagingDisk, $file['object_key'], ['reason' => 'outside_processed_namespace']);

                continue;
            }

            $isActive = MediaStagingLease::isActive($stagingObject['operation_id']);
            if ($isActive) {
                $report['counts']['inflight_staging']++;
            } else {
                $report['counts']['abandoned_staging']++;
            }

            $candidate = $recordObservations
                ? $this->recordCandidate(
                    disk: $stagingDisk,
                    objectKey: $file['object_key'],
                    kind: 'staging',
                    cafeId: null,
                    mediaAssetId: null,
                    mediaAssetVariantId: null,
                    stagingOperationId: $stagingObject['operation_id'],
                    sizeBytes: (int) $file['size_bytes'],
                    firstSeenAt: $now,
                    eligibleAfter: $now->copy()->addHours($stagingRetentionHours),
                    rearmTerminal: true,
                )
                : null;
            $this->addItem($report, $isActive ? 'staging_inflight' : 'staging_candidate', $stagingDisk, $file['object_key'], [
                'operation_id' => $stagingObject['operation_id'],
                'first_seen_at' => $candidate['first_seen_at'] ?? null,
                'eligible_after' => $candidate['eligible_after'] ?? null,
            ]);
            if ($recordObservations && $candidate !== null) {
                $report['counts']['candidates_recorded']++;
            }
        }

        $report['message'] = $recordObservations
            ? 'Observation records were updated; no files were changed or deleted.'
            : 'Read-only reconciliation; no database records or files were changed.';

        return $report;
    }

    /** @param list<string> $assetIds
     * @return array{cafe_profile: list<int|string>, promotion: list<int|string>, menu_item: list<int|string>}
     */
    private function currentReferenceIds(array $assetIds): array
    {
        if ($assetIds === []) {
            return ['cafe_profile' => [], 'promotion' => [], 'menu_item' => []];
        }

        return [
            'cafe_profile' => DB::table('cafes')->whereIn('profile_media_id', $assetIds)->pluck('profile_media_id')->all(),
            'promotion' => DB::table('cafe_promotions')->whereIn('media_asset_id', $assetIds)->pluck('media_asset_id')->all(),
            'menu_item' => DB::table('menu_items')->whereIn('image_media_id', $assetIds)->pluck('image_media_id')->all(),
        ];
    }

    private function expectedAssetKey(MediaAsset $asset): ?string
    {
        if (! $asset->purpose instanceof MediaPurpose) {
            return null;
        }

        return 'cafes/'.$asset->cafe_id.'/'.$asset->purpose->objectDirectory().'/'.$asset->getKey().'.webp';
    }

    private function expectedVariantKey(MediaAsset $asset, string $variantType): string
    {
        return 'cafes/'.$asset->cafe_id.'/'.$asset->purpose->objectDirectory().'/'.$asset->getKey().'/'.$variantType.'.webp';
    }

    /** @return array{same_disk: array<string, true>, other_disk: array<string, true>} */
    private function registeredKeysForDisk(string $disk, array $objectKeys): array
    {
        if ($objectKeys === []) {
            return ['same_disk' => [], 'other_disk' => []];
        }

        $assets = DB::table('media_assets')->whereIn('object_key', $objectKeys)->get(['disk', 'object_key']);
        $variants = DB::table('media_asset_variants')->whereIn('object_key', $objectKeys)->get(['disk', 'object_key']);
        $registered = $assets->concat($variants);
        $sameDisk = [];
        $otherDisk = [];
        foreach ($registered as $entry) {
            if ($entry->disk === $disk) {
                $sameDisk[$entry->object_key] = true;
            } else {
                $otherDisk[$entry->object_key] = true;
            }
        }

        return ['same_disk' => $sameDisk, 'other_disk' => $otherDisk];
    }

    private function cafeIdFromManagedKey(string $objectKey): ?int
    {
        if (preg_match('#^cafes/([0-9]+)/#', $objectKey, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /** @param array<string, mixed> $report
     * @param  array<string, mixed>  $details
     */
    private function addItem(array &$report, string $type, string $disk, string $objectKey, array $details): void
    {
        if (count($report['items']) >= (int) $report['limit'] * 4) {
            $report['truncated'] = true;

            return;
        }

        $report['items'][] = [
            'type' => $type,
            'disk' => $disk,
            'object_key_hash' => substr(hash('sha256', $objectKey), 0, 16),
            ...$details,
        ];
    }

    /** @return array<string, mixed>|null */
    private function recordCandidate(
        string $disk,
        string $objectKey,
        string $kind,
        ?int $cafeId,
        ?string $mediaAssetId,
        ?string $mediaAssetVariantId,
        ?string $stagingOperationId,
        int $sizeBytes,
        mixed $firstSeenAt,
        mixed $eligibleAfter,
        bool $rearmTerminal = false,
    ): ?array {
        $hash = hash('sha256', $objectKey);
        $existing = DB::table('media_cleanup_candidates')
            ->where('disk', $disk)
            ->where('object_key_hash', $hash)
            ->first();

        if ($existing === null) {
            $candidateId = (string) Str::ulid();
            DB::table('media_cleanup_candidates')->insertOrIgnore([
                'id' => $candidateId,
                'disk' => $disk,
                'object_key' => $objectKey,
                'object_key_hash' => $hash,
                'kind' => $kind,
                'cafe_id' => $cafeId,
                'media_asset_id' => $mediaAssetId,
                'media_asset_variant_id' => $mediaAssetVariantId,
                'staging_operation_id' => $stagingOperationId,
                'size_bytes' => max(0, $sizeBytes),
                'first_seen_at' => $firstSeenAt,
                'last_seen_at' => now(),
                'eligible_after' => $eligibleAfter,
                'state' => 'observed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $existing = DB::table('media_cleanup_candidates')
                ->where('disk', $disk)
                ->where('object_key_hash', $hash)
                ->first();
        }

        $isReadyAssetRetirement = $existing !== null
            && $existing->kind === 'unreferenced_ready'
            && $kind === 'retired_primary'
            && (string) $existing->media_asset_id === (string) $mediaAssetId;
        $isRearmedTerminal = $existing !== null
            && $rearmTerminal
            && in_array($existing->state, ['deleted', 'missing'], true);

        if ($existing === null
            || ($existing->kind !== $kind && ! $isReadyAssetRetirement)
            || $existing->object_key !== $objectKey
            || (string) ($existing->media_asset_id ?? '') !== (string) ($mediaAssetId ?? '')
            || (string) ($existing->media_asset_variant_id ?? '') !== (string) ($mediaAssetVariantId ?? '')) {
            return null;
        }

        $updates = [
            'last_seen_at' => now(),
            'size_bytes' => max(0, $sizeBytes),
            'updated_at' => now(),
        ];

        if (($isReadyAssetRetirement && in_array($existing->state, ['retired', 'missing'], true)) || $isRearmedTerminal) {
            $updates += [
                'kind' => $kind,
                'first_seen_at' => $firstSeenAt,
                'eligible_after' => $eligibleAfter,
                'state' => 'observed',
                'claim_token' => null,
                'claimed_at' => null,
                'claim_expires_at' => null,
                'completed_at' => null,
                'last_error_class' => null,
            ];
        }

        DB::table('media_cleanup_candidates')
            ->where('id', $existing->id)
            ->whereIn('state', ['observed', 'failed', 'claimed', 'retired', 'missing', 'deleted'])
            ->update($updates);

        $updated = DB::table('media_cleanup_candidates')->where('id', $existing->id)->first();

        return $updated === null ? null : (array) $updated;
    }

    /** @param array<string, mixed> $scan
     * @return array<string, mixed>
     */
    private function scanSummary(array $scan): array
    {
        return [
            'disk' => $scan['disk'],
            'supported' => $scan['supported'],
            'root_available' => $scan['root_available'],
            'files_returned' => count($scan['files']),
            'scanned_entries' => $scan['scanned_entries'],
            'files_seen' => $scan['files_seen'],
            'next_offset' => $scan['next_offset'],
            'truncated' => $scan['truncated'],
            'symlink_count' => $scan['symlink_count'],
            'error' => $scan['error'],
        ];
    }
}
