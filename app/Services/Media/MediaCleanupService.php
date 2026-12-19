<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MediaCleanupService
{
    public function __construct(
        private readonly MediaFilesystemScanner $scanner,
    ) {}

    /** @return array<string, mixed> */
    public function run(int $limit, bool $execute): array
    {
        $limit = max(1, min(100, (int) config('media.cleanup.batch_size', 100), $limit));
        $runId = (string) Str::ulid();
        $result = [
            'run_id' => $runId,
            'mode' => $execute ? 'execute' : 'dry-run',
            'execution_enabled' => (bool) config('media.cleanup.execution_enabled', false),
            'limit' => $limit,
            'candidates_discovered' => 0,
            'eligible_candidates' => 0,
            'skipped_candidates' => 0,
            'missing_files' => 0,
            'actual_reclaimed_bytes' => 0,
            'estimated_reclaimable_bytes' => 0,
            'errors' => 0,
            'remaining_candidates' => 0,
            'skip_reasons' => [],
            'items' => [],
            'message' => '',
        ];

        if ($execute && ! (bool) config('media.cleanup.execution_enabled', false)) {
            $result['message'] = 'Execution is disabled by configuration. No files or database state were changed.';

            return $result;
        }

        $candidates = DB::table('media_cleanup_candidates')
            ->whereIn('state', ['observed', 'failed', 'claimed'])
            ->orderBy('eligible_after')
            ->orderBy('id')
            ->limit($limit)
            ->get();
        $result['candidates_discovered'] = $candidates->count();

        foreach ($candidates as $candidate) {
            $eligibility = $this->validateCandidate($candidate, lockRegisteredRows: false);
            if (! $eligibility['eligible']) {
                $this->recordSkip($result, $candidate, $eligibility['reason']);

                continue;
            }

            $result['eligible_candidates']++;
            if ($eligibility['file_status'] === 'available') {
                if ($candidate->kind !== 'unreferenced_ready') {
                    $result['estimated_reclaimable_bytes'] += (int) $eligibility['size_bytes'];
                }
            } elseif (! $execute) {
                $result['missing_files']++;
            }

            $this->addItem($result, [
                'candidate_id' => (string) $candidate->id,
                'kind' => $candidate->kind,
                'disk' => $candidate->disk,
                'object_key_hash' => substr((string) $candidate->object_key_hash, 0, 16),
                'file_status' => $eligibility['file_status'],
                'estimated_bytes' => $candidate->kind === 'unreferenced_ready' ? 0 : (int) ($eligibility['size_bytes'] ?? 0),
                'eligible_after' => $candidate->eligible_after,
                'result' => $execute ? 'pending' : 'dry-run-only',
            ]);

            if ($execute) {
                $execution = $this->executeCandidate($candidate, $runId);
                $this->applyExecutionResult($result, $candidate, $execution);
            }
        }

        $result['remaining_candidates'] = (int) DB::table('media_cleanup_candidates')
            ->whereIn('state', ['observed', 'failed', 'claimed'])
            ->count();
        $result['message'] = $execute
            ? 'Cleanup execution completed for this bounded batch; candidate metadata was retained.'
            : 'Dry run only; no files or database state were changed. Use media:reconcile --record-observations before evaluating newly discovered orphans.';

        return $result;
    }

    /** @return array{eligible: bool, reason: ?string, file_status: string, size_bytes: ?int} */
    private function validateCandidate(object $candidate, bool $lockRegisteredRows): array
    {
        if (! hash_equals((string) $candidate->object_key_hash, hash('sha256', (string) $candidate->object_key))) {
            return $this->skipped('candidate_identity_mismatch');
        }

        if ($candidate->state === 'deleted' || $candidate->state === 'missing') {
            return $this->skipped('already_completed');
        }

        if ($candidate->state === 'claimed'
            && $candidate->claim_expires_at !== null
            && CarbonImmutable::parse($candidate->claim_expires_at)->isFuture()) {
            return $this->skipped('another_worker_claimed_candidate');
        }

        if ($candidate->eligible_after === null || CarbonImmutable::parse($candidate->eligible_after)->isFuture()) {
            return $this->skipped('retention_period_not_elapsed');
        }

        $mediaDisk = (string) config('media.disk');
        $stagingDisk = (string) config('media.staging_disk');
        $expectedDisk = $candidate->kind === 'staging' ? $stagingDisk : $mediaDisk;
        if ($candidate->disk !== $expectedDisk) {
            return $this->skipped('unexpected_disk');
        }

        if (in_array($candidate->kind, ['retired_primary', 'retired_variant'], true)) {
            $asset = MediaAsset::query()
                ->whereKey($candidate->media_asset_id)
                ->where('cafe_id', $candidate->cafe_id)
                ->when($lockRegisteredRows, fn ($query) => $query->lockForUpdate())
                ->first();
            if (! $asset instanceof MediaAsset || $asset->status !== MediaStatus::RETIRED || $asset->retired_at === null) {
                return $this->skipped('asset_not_retired_or_tenant_mismatch');
            }

            $retiredAt = CarbonImmutable::parse($asset->retired_at);
            $retentionDays = max(1, (int) config('media.cleanup.retired_retention_days', 30));
            if ($retiredAt->addDays($retentionDays)->isFuture()) {
                return $this->skipped('retired_media_retention_not_elapsed');
            }

            if ($this->hasCurrentReference((string) $asset->getKey())) {
                return $this->skipped('current_reference_exists');
            }

            if (! $asset->purpose instanceof MediaPurpose
                || $asset->disk !== $mediaDisk
                || ! $this->scanner->isManagedMediaKey($asset->object_key)) {
                return $this->skipped('asset_disk_or_key_not_managed');
            }

            if ($candidate->kind === 'retired_primary') {
                $expectedKey = 'cafes/'.$asset->cafe_id.'/'.$asset->purpose->objectDirectory().'/'.$asset->getKey().'.webp';
                if ($candidate->media_asset_variant_id !== null || $candidate->object_key !== $asset->object_key || $candidate->object_key !== $expectedKey) {
                    return $this->skipped('primary_candidate_identity_mismatch');
                }
            } else {
                $variant = MediaAssetVariant::query()
                    ->whereKey($candidate->media_asset_variant_id)
                    ->where('cafe_id', $asset->cafe_id)
                    ->where('media_asset_id', $asset->getKey())
                    ->when($lockRegisteredRows, fn ($query) => $query->lockForUpdate())
                    ->first();
                if (! $variant instanceof MediaAssetVariant
                    || $variant->status !== MediaStatus::RETIRED
                    || $candidate->object_key !== $variant->object_key
                    || $variant->disk !== $mediaDisk) {
                    return $this->skipped('variant_candidate_identity_mismatch');
                }

                $allowedVariantTypes = array_keys((array) config('media.'.$asset->purpose->configurationKey().'.variants', []));
                $expectedKey = 'cafes/'.$asset->cafe_id.'/'.$asset->purpose->objectDirectory().'/'.$asset->getKey().'/'.$variant->variant_type.'.webp';
                if (! in_array($variant->variant_type, $allowedVariantTypes, true) || $variant->object_key !== $expectedKey) {
                    return $this->skipped('variant_type_or_key_not_managed');
                }
            }
        } elseif ($candidate->kind === 'unreferenced_ready') {
            $asset = MediaAsset::query()
                ->whereKey($candidate->media_asset_id)
                ->where('cafe_id', $candidate->cafe_id)
                ->when($lockRegisteredRows, fn ($query) => $query->lockForUpdate())
                ->first();
            if (! $asset instanceof MediaAsset
                || $asset->status !== MediaStatus::READY
                || $asset->retired_at !== null
                || ! $asset->purpose instanceof MediaPurpose
                || $asset->disk !== $mediaDisk
                || ! $this->scanner->isManagedMediaKey($asset->object_key)) {
                return $this->skipped('unreferenced_asset_not_ready_or_tenant_mismatch');
            }

            $expectedKey = 'cafes/'.$asset->cafe_id.'/'.$asset->purpose->objectDirectory().'/'.$asset->getKey().'.webp';
            if ($candidate->media_asset_variant_id !== null
                || $candidate->object_key !== $asset->object_key
                || $candidate->object_key !== $expectedKey
                || $this->hasCurrentReference((string) $asset->getKey())) {
                return $this->skipped('unreferenced_asset_identity_or_reference_mismatch');
            }

            $firstSeenAt = CarbonImmutable::parse($candidate->first_seen_at);
            $graceDays = max(1, (int) config('media.cleanup.orphan_grace_days', 7));
            if ($firstSeenAt->addDays($graceDays)->isFuture()) {
                return $this->skipped('unreferenced_asset_grace_period_not_elapsed');
            }
        } elseif ($candidate->kind === 'orphan') {
            if (! $this->scanner->isManagedMediaKey($candidate->object_key)
                || $candidate->cafe_id !== null && $this->cafeIdFromKey($candidate->object_key) !== (int) $candidate->cafe_id) {
                return $this->skipped('orphan_key_or_tenant_invalid');
            }

            $firstSeenAt = CarbonImmutable::parse($candidate->first_seen_at);
            $graceDays = max(1, (int) config('media.cleanup.orphan_grace_days', 7));
            if ($firstSeenAt->addDays($graceDays)->isFuture()) {
                return $this->skipped('orphan_grace_period_not_elapsed');
            }

            $registeredAsset = DB::table('media_assets')->where('object_key', $candidate->object_key)->exists();
            $registeredVariant = DB::table('media_asset_variants')->where('object_key', $candidate->object_key)->exists();
            if ($registeredAsset || $registeredVariant) {
                return $this->skipped('object_is_registered');
            }
        } elseif ($candidate->kind === 'staging') {
            $stagingObject = $this->scanner->stagingObject($candidate->object_key);
            if ($stagingObject === null || $stagingObject['operation_id'] !== $candidate->staging_operation_id) {
                return $this->skipped('staging_key_invalid');
            }

            $firstSeenAt = CarbonImmutable::parse($candidate->first_seen_at);
            $retentionHours = max(1, (int) config('media.cleanup.staging_retention_hours', 24));
            if ($firstSeenAt->addHours($retentionHours)->isFuture()) {
                return $this->skipped('staging_retention_not_elapsed');
            }
        } else {
            return $this->skipped('candidate_kind_not_deletable');
        }

        if (! $this->scanner->isSafeRelativeKey((string) $candidate->object_key)) {
            return $this->skipped('unsafe_object_key');
        }

        $file = $this->scanner->inspect($candidate->disk, $candidate->object_key);
        if ($file['status'] === 'unsafe') {
            return $this->skipped('symlink_or_path_escape');
        }

        return [
            'eligible' => true,
            'reason' => null,
            'file_status' => $file['status'],
            'size_bytes' => $file['size_bytes'] ?? (int) ($candidate->size_bytes ?? 0),
        ];
    }

    /** @return array{outcome: string, bytes: int, reason: ?string} */
    private function executeCandidate(object $candidate, string $runId): array
    {
        $cleanupLease = MediaCleanupLease::tryAcquire((string) $candidate->id);
        if ($cleanupLease === null) {
            return ['outcome' => 'skipped', 'bytes' => 0, 'reason' => 'cleanup_operation_inflight'];
        }

        $claim = null;
        $stagingLease = null;
        try {
            $claim = $this->claim($candidate, $runId);
            if ($claim['token'] === null) {
                return ['outcome' => 'skipped', 'bytes' => 0, 'reason' => $claim['reason']];
            }

            if ($candidate->kind === 'staging') {
                $stagingLease = MediaStagingLease::tryAcquire((string) $candidate->staging_operation_id);
                if ($stagingLease === null) {
                    $this->finishAttempt($candidate, $claim['token'], $claim['attempt_id'], 'skipped', 0, 'staging_operation_inflight');

                    return ['outcome' => 'skipped', 'bytes' => 0, 'reason' => 'staging_operation_inflight'];
                }
            }

            $revalidated = $this->validateCandidate($candidate, lockRegisteredRows: false);
            if (! $revalidated['eligible']) {
                $this->finishAttempt($candidate, $claim['token'], $claim['attempt_id'], 'skipped', 0, $revalidated['reason']);

                return ['outcome' => 'skipped', 'bytes' => 0, 'reason' => $revalidated['reason']];
            }

            if ($candidate->kind === 'unreferenced_ready') {
                $retired = $this->retireUnreferencedAsset($candidate, $claim['token'], $claim['attempt_id']);

                return $retired
                    ? ['outcome' => 'retired', 'bytes' => 0, 'reason' => null]
                    : ['outcome' => 'skipped', 'bytes' => 0, 'reason' => 'unreferenced_asset_changed'];
            }

            if ($revalidated['file_status'] === 'missing') {
                $this->finishAttempt($candidate, $claim['token'], $claim['attempt_id'], 'missing', 0, null);

                return ['outcome' => 'missing', 'bytes' => 0, 'reason' => null];
            }

            $deleted = $this->scanner->delete($candidate->disk, $candidate->object_key);
            if (! $deleted['deleted']) {
                if ($deleted['reason'] === 'missing') {
                    $this->finishAttempt($candidate, $claim['token'], $claim['attempt_id'], 'missing', 0, null);

                    return ['outcome' => 'missing', 'bytes' => 0, 'reason' => null];
                }

                $this->finishAttempt($candidate, $claim['token'], $claim['attempt_id'], 'failed', 0, $deleted['reason']);

                return ['outcome' => 'failed', 'bytes' => 0, 'reason' => $deleted['reason']];
            }

            $this->finishAttempt(
                $candidate,
                $claim['token'],
                $claim['attempt_id'],
                'deleted',
                $deleted['size_bytes'],
                null,
            );

            return ['outcome' => 'deleted', 'bytes' => $deleted['size_bytes'], 'reason' => null];
        } catch (Throwable $exception) {
            if ($claim !== null && $claim['token'] !== null && $claim['attempt_id'] !== null) {
                $this->safelyFinishAttempt($candidate, $claim['token'], $claim['attempt_id'], 'failed', $exception::class);
            }

            return ['outcome' => 'failed', 'bytes' => 0, 'reason' => $exception::class];
        } finally {
            if ($stagingLease instanceof MediaStagingLease) {
                $this->releaseStagingLease($stagingLease, (string) $candidate->staging_operation_id);
            }
            $cleanupLease->release();
        }
    }

    private function safelyFinishAttempt(object $candidate, string $token, string $attemptId, string $outcome, string $errorClass): void
    {
        try {
            $this->finishAttempt($candidate, $token, $attemptId, $outcome, 0, $errorClass);
        } catch (Throwable $exception) {
            Log::error('Media cleanup outcome could not be persisted; the claim will be recovered after expiry.', [
                'candidate_id' => (string) $candidate->id,
                'claim_token_hash' => hash('sha256', $token),
                'exception' => $exception::class,
            ]);
        }
    }

    /** @return array{token: ?string, attempt_id: ?string, reason: ?string} */
    private function claim(object $candidate, string $runId): array
    {
        return DB::transaction(function () use ($candidate, $runId): array {
            $lockedCandidate = DB::table('media_cleanup_candidates')
                ->where('id', $candidate->id)
                ->lockForUpdate()
                ->first();
            if ($lockedCandidate === null) {
                return ['token' => null, 'attempt_id' => null, 'reason' => 'candidate_disappeared'];
            }

            $eligibility = $this->validateCandidate($lockedCandidate, lockRegisteredRows: true);
            if (! $eligibility['eligible']) {
                return ['token' => null, 'attempt_id' => null, 'reason' => $eligibility['reason']];
            }

            $now = now();
            if ($lockedCandidate->state === 'claimed'
                && $lockedCandidate->claim_expires_at !== null
                && CarbonImmutable::parse($lockedCandidate->claim_expires_at)->isFuture()) {
                return ['token' => null, 'attempt_id' => null, 'reason' => 'another_worker_claimed_candidate'];
            }

            if ($lockedCandidate->state === 'claimed' && $lockedCandidate->claim_token !== null) {
                DB::table('media_cleanup_attempts')
                    ->where('candidate_id', $lockedCandidate->id)
                    ->where('claim_token', $lockedCandidate->claim_token)
                    ->where('outcome', 'started')
                    ->update(['outcome' => 'interrupted', 'finished_at' => $now, 'updated_at' => $now]);
            }

            $token = (string) Str::ulid();
            $attemptId = (string) Str::ulid();
            $claimMinutes = max(1, (int) config('media.cleanup.claim_minutes', 30));
            DB::table('media_cleanup_candidates')->where('id', $lockedCandidate->id)->update([
                'state' => 'claimed',
                'claim_token' => $token,
                'claimed_at' => $now,
                'claim_expires_at' => $now->copy()->addMinutes($claimMinutes),
                'attempt_count' => (int) $lockedCandidate->attempt_count + 1,
                'last_attempted_at' => $now,
                'last_error_class' => null,
                'updated_at' => $now,
            ]);
            DB::table('media_cleanup_attempts')->insert([
                'id' => $attemptId,
                'run_id' => $runId,
                'candidate_id' => $lockedCandidate->id,
                'claim_token' => $token,
                'outcome' => 'started',
                'started_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return ['token' => $token, 'attempt_id' => $attemptId, 'reason' => null];
        }, attempts: 3);
    }

    private function finishAttempt(
        object $candidate,
        string $token,
        string $attemptId,
        string $outcome,
        int $bytes,
        ?string $errorClass,
    ): void {
        DB::transaction(function () use ($candidate, $token, $attemptId, $outcome, $bytes, $errorClass): void {
            $now = now();
            $attemptUpdated = DB::table('media_cleanup_attempts')
                ->where('id', $attemptId)
                ->where('claim_token', $token)
                ->where('outcome', 'started')
                ->update([
                    'outcome' => $outcome,
                    'finished_at' => $now,
                    'bytes_reclaimed' => $outcome === 'deleted' ? $bytes : 0,
                    'error_class' => $errorClass,
                    'updated_at' => $now,
                ]);

            if ($attemptUpdated !== 1) {
                return;
            }

            $state = match ($outcome) {
                'deleted' => 'deleted',
                'missing' => 'missing',
                'failed' => 'failed',
                default => 'observed',
            };
            DB::table('media_cleanup_candidates')
                ->where('id', $candidate->id)
                ->where('claim_token', $token)
                ->update([
                    'state' => $state,
                    'claim_token' => null,
                    'claimed_at' => null,
                    'claim_expires_at' => null,
                    'completed_at' => in_array($state, ['deleted', 'missing'], true) ? $now : null,
                    'last_error_class' => $errorClass,
                    'updated_at' => $now,
                ]);
        }, attempts: 3);
    }

    private function retireUnreferencedAsset(object $candidate, string $token, string $attemptId): bool
    {
        return DB::transaction(function () use ($candidate, $token, $attemptId): bool {
            $lockedCandidate = DB::table('media_cleanup_candidates')
                ->where('id', $candidate->id)
                ->where('state', 'claimed')
                ->where('claim_token', $token)
                ->lockForUpdate()
                ->first();
            $asset = MediaAsset::query()
                ->whereKey($candidate->media_asset_id)
                ->where('cafe_id', $candidate->cafe_id)
                ->lockForUpdate()
                ->first();

            if ($lockedCandidate === null
                || ! $asset instanceof MediaAsset
                || $asset->status !== MediaStatus::READY
                || $this->hasCurrentReference((string) $asset->getKey())) {
                DB::table('media_cleanup_attempts')
                    ->where('id', $attemptId)
                    ->where('claim_token', $token)
                    ->where('outcome', 'started')
                    ->update([
                        'outcome' => 'skipped',
                        'finished_at' => now(),
                        'error_class' => 'eligibility_changed',
                        'updated_at' => now(),
                    ]);
                DB::table('media_cleanup_candidates')
                    ->where('id', $candidate->id)
                    ->where('claim_token', $token)
                    ->update([
                        'state' => 'observed',
                        'claim_token' => null,
                        'claimed_at' => null,
                        'claim_expires_at' => null,
                        'last_error_class' => 'eligibility_changed',
                        'updated_at' => now(),
                    ]);

                return false;
            }

            $retiredAt = now();
            $asset->forceFill([
                'status' => MediaStatus::RETIRED,
                'retired_at' => $retiredAt,
            ])->save();

            DB::table('media_cleanup_attempts')
                ->where('id', $attemptId)
                ->where('claim_token', $token)
                ->where('outcome', 'started')
                ->update([
                    'outcome' => 'retired',
                    'finished_at' => $retiredAt,
                    'bytes_reclaimed' => 0,
                    'updated_at' => $retiredAt,
                ]);
            DB::table('media_cleanup_candidates')
                ->where('id', $candidate->id)
                ->where('claim_token', $token)
                ->update([
                    'kind' => 'retired_primary',
                    'state' => 'observed',
                    'first_seen_at' => $retiredAt,
                    'last_seen_at' => $retiredAt,
                    'eligible_after' => $retiredAt->copy()->addDays(max(1, (int) config('media.cleanup.retired_retention_days', 30))),
                    'claim_token' => null,
                    'claimed_at' => null,
                    'claim_expires_at' => null,
                    'completed_at' => null,
                    'last_error_class' => null,
                    'updated_at' => $retiredAt,
                ]);

            return true;
        }, attempts: 3);
    }

    private function releaseStagingLease(MediaStagingLease $lease, string $operationId): void
    {
        $stagingDisk = (string) config('media.staging_disk');
        foreach (['primary', 'thumbnail', 'standard'] as $variant) {
            $key = 'processed/'.$operationId.'-'.$variant.'.webp';
            if ($this->scanner->inspect($stagingDisk, $key)['status'] === 'available') {
                $lease->release();

                return;
            }
        }

        $pending = DB::table('media_cleanup_candidates')
            ->where('staging_operation_id', $operationId)
            ->whereNotIn('state', ['deleted', 'missing'])
            ->exists();
        $lease->release(removeLockFile: ! $pending);
    }

    private function hasCurrentReference(string $mediaAssetId): bool
    {
        return DB::table('cafes')->where('profile_media_id', $mediaAssetId)->exists()
            || DB::table('cafe_promotions')->where('media_asset_id', $mediaAssetId)->exists()
            || DB::table('menu_items')->where('image_media_id', $mediaAssetId)->exists();
    }

    private function cafeIdFromKey(string $objectKey): ?int
    {
        return preg_match('#^cafes/([0-9]+)/#', $objectKey, $matches) === 1 ? (int) $matches[1] : null;
    }

    /** @return array{eligible: false, reason: string, file_status: string, size_bytes: null} */
    private function skipped(string $reason): array
    {
        return [
            'eligible' => false,
            'reason' => $reason,
            'file_status' => 'skipped',
            'size_bytes' => null,
        ];
    }

    /** @param array<string, mixed> $result */
    private function recordSkip(array &$result, object $candidate, string $reason): void
    {
        $result['skipped_candidates']++;
        $result['skip_reasons'][$reason] = (int) ($result['skip_reasons'][$reason] ?? 0) + 1;
        $this->addItem($result, [
            'candidate_id' => (string) $candidate->id,
            'kind' => (string) $candidate->kind,
            'disk' => (string) $candidate->disk,
            'object_key_hash' => substr((string) $candidate->object_key_hash, 0, 16),
            'result' => 'skipped',
            'reason' => $reason,
        ]);
    }

    /** @param array<string, mixed> $result
     * @param  array{outcome: string, bytes: int, reason: ?string}  $execution
     */
    private function applyExecutionResult(array &$result, object $candidate, array $execution): void
    {
        $index = count($result['items']) - 1;
        if ($index >= 0 && ($result['items'][$index]['candidate_id'] ?? null) === (string) $candidate->id) {
            $result['items'][$index]['result'] = $execution['outcome'];
            if ($execution['reason'] !== null) {
                $result['items'][$index]['reason'] = $execution['reason'];
            }
        }

        if ($execution['outcome'] === 'deleted') {
            $result['actual_reclaimed_bytes'] += $execution['bytes'];
        } elseif ($execution['outcome'] === 'retired') {
            $index = count($result['items']) - 1;
            if ($index >= 0 && ($result['items'][$index]['candidate_id'] ?? null) === (string) $candidate->id) {
                $result['items'][$index]['physical_deletion'] = 'deferred_by_retired_media_retention';
            }
        } elseif ($execution['outcome'] === 'missing') {
            $result['missing_files']++;
        } elseif ($execution['outcome'] === 'failed') {
            $result['errors']++;
        } elseif ($execution['outcome'] === 'skipped') {
            $result['skipped_candidates']++;
            $reason = $execution['reason'] ?? 'unknown';
            $result['skip_reasons'][$reason] = (int) ($result['skip_reasons'][$reason] ?? 0) + 1;
        }
    }

    /** @param array<string, mixed> $result
     * @param  array<string, mixed>  $item
     */
    private function addItem(array &$result, array $item): void
    {
        if (count($result['items']) < (int) $result['limit']) {
            $result['items'][] = $item;
        }
    }
}
