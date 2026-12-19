<?php

namespace Tests\Feature;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\MediaAssetVariant;
use App\Models\User;
use App\Services\Media\MediaCleanupService;
use App\Services\Media\MediaFilesystemScanner;
use App\Services\Media\MediaReconciliationService;
use App\Services\Media\MediaStagingLease;
use App\Services\Media\MediaUsageService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MediaStorageLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryRoot = sys_get_temp_dir().'/cafefinder-media-lifecycle-'.(string) Str::ulid();
        mkdir($this->temporaryRoot, 0700, true);
        config([
            'media.disk' => 'media',
            'media.staging_disk' => 'media-staging',
            'media.staging_lock_path' => $this->temporaryRoot.'/locks',
            'media.cleanup_lock_path' => $this->temporaryRoot.'/cleanup-locks',
            'media.cleanup.batch_size' => 100,
            'media.cleanup.execution_enabled' => false,
            'filesystems.disks.media.root' => $this->temporaryRoot.'/media',
            'filesystems.disks.media-staging.root' => $this->temporaryRoot.'/staging',
        ]);
        Storage::forgetDisk('media');
        Storage::forgetDisk('media-staging');
    }

    protected function tearDown(): void
    {
        $this->deleteDisposableDirectory($this->temporaryRoot);

        parent::tearDown();
    }

    public function test_cleanup_defaults_to_read_only_and_requires_both_execution_gates(): void
    {
        $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
        Storage::disk('media')->put($asset->object_key, str_repeat('x', 37));
        $reconciliation = app(MediaReconciliationService::class)->reconcile(100, true);

        $before = DB::table('media_cleanup_candidates')->first();
        $this->assertNotNull($before, json_encode($reconciliation));
        $disabledExecution = app(MediaCleanupService::class)->run(100, true);
        $this->assertSame('execute', $disabledExecution['mode']);
        $this->assertFalse($disabledExecution['execution_enabled']);
        $this->assertSame(0, $disabledExecution['candidates_discovered']);
        $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
        $this->assertSame($before->state, DB::table('media_cleanup_candidates')->first()->state);
        $this->assertDatabaseCount('media_cleanup_attempts', 0);

        $dryRun = app(MediaCleanupService::class)->run(100, false);
        $this->assertSame('dry-run', $dryRun['mode']);
        $this->assertSame(1, $dryRun['eligible_candidates']);
        $this->assertSame(37, $dryRun['estimated_reclaimable_bytes']);
        $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
        $this->assertSame($before->state, DB::table('media_cleanup_candidates')->first()->state);
        $this->assertDatabaseCount('media_cleanup_attempts', 0);

        config(['media.cleanup.execution_enabled' => true]);
        $executed = app(MediaCleanupService::class)->run(100, true);
        $this->assertSame(37, $executed['actual_reclaimed_bytes']);
        $this->assertFalse(Storage::disk('media')->exists($asset->object_key));
        $this->assertSame(MediaStatus::RETIRED, $asset->fresh()->status);
        $this->assertDatabaseHas('media_cleanup_candidates', ['id' => $before->id, 'state' => 'deleted']);
        $this->assertDatabaseCount('media_assets', 1);
        $this->assertDatabaseHas('media_cleanup_attempts', ['candidate_id' => $before->id, 'outcome' => 'deleted']);
    }

    public function test_cleanup_deletes_retired_primary_and_variants_but_preserves_registry_history(): void
    {
        $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
        $variant = MediaAssetVariant::query()->create([
            'id' => (string) Str::ulid(),
            'cafe_id' => $asset->cafe_id,
            'media_asset_id' => $asset->getKey(),
            'variant_type' => 'thumbnail',
            'disk' => 'media',
            'object_key' => "cafes/{$asset->cafe_id}/profile/{$asset->getKey()}/thumbnail.webp",
            'mime_type' => 'image/webp',
            'size_bytes' => 19,
            'width' => 100,
            'height' => 75,
            'status' => MediaStatus::RETIRED,
        ]);
        Storage::disk('media')->put($asset->object_key, str_repeat('a', 37));
        Storage::disk('media')->put($variant->object_key, str_repeat('b', 19));

        app(MediaReconciliationService::class)->reconcile(100, true);
        config(['media.cleanup.execution_enabled' => true]);
        $result = app(MediaCleanupService::class)->run(100, true);

        $this->assertSame(2, $result['eligible_candidates']);
        $this->assertSame(56, $result['actual_reclaimed_bytes']);
        $this->assertFalse(Storage::disk('media')->exists($asset->object_key));
        $this->assertFalse(Storage::disk('media')->exists($variant->object_key));
        $this->assertDatabaseHas('media_assets', ['id' => $asset->getKey(), 'status' => MediaStatus::RETIRED->value]);
        $this->assertDatabaseHas('media_asset_variants', ['id' => $variant->getKey(), 'status' => MediaStatus::RETIRED->value]);
        $this->assertDatabaseCount('media_cleanup_attempts', 2);
    }

    public function test_active_references_and_unreferenced_ready_media_are_never_physically_deleted(): void
    {
        $active = $this->mediaAsset();
        Cafe::query()->findOrFail($active->cafe_id)->forceFill(['profile_media_id' => $active->getKey()])->save();
        Storage::disk('media')->put($active->object_key, 'active');
        $candidateId = $this->cleanupCandidate($active, now()->subDays(40));

        $activeReport = app(MediaCleanupService::class)->run(100, false);
        $this->assertSame(0, $activeReport['eligible_candidates']);
        $this->assertSame('asset_not_retired_or_tenant_mismatch', $activeReport['items'][0]['reason']);

        $unreferenced = $this->mediaAsset();
        Storage::disk('media')->put($unreferenced->object_key, 'unreferenced');
        app(MediaReconciliationService::class)->reconcile(100, true);
        $unreferencedCandidate = DB::table('media_cleanup_candidates')->where('media_asset_id', $unreferenced->getKey())->first();
        $this->assertNotNull($unreferencedCandidate);
        $this->assertSame('unreferenced_ready', $unreferencedCandidate->kind);

        config(['media.cleanup.execution_enabled' => true]);
        $tooEarly = app(MediaCleanupService::class)->run(100, true);
        $this->assertSame(0, $tooEarly['actual_reclaimed_bytes']);
        $this->assertTrue(Storage::disk('media')->exists($active->object_key));
        $this->assertTrue(Storage::disk('media')->exists($unreferenced->object_key));
        $this->assertSame(MediaStatus::READY, $unreferenced->fresh()->status);
        $this->assertDatabaseHas('media_cleanup_candidates', ['id' => $candidateId, 'state' => 'observed']);
    }

    public function test_reconciliation_reports_retired_assets_still_referenced_as_active_issues(): void
    {
        $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
        Cafe::query()->findOrFail($asset->cafe_id)->forceFill(['profile_media_id' => $asset->getKey()])->save();
        Storage::disk('media')->put($asset->object_key, 'retired-but-referenced');

        $report = app(MediaReconciliationService::class)->reconcile(100);
        $issueTypes = array_column($report['items'], 'type');

        $this->assertSame(1, $report['counts']['active_references_available']);
        $this->assertSame(1, $report['counts']['retired_files_available']);
        $this->assertContains('retired_asset_still_referenced', $issueTypes);
        $this->assertDatabaseCount('media_cleanup_candidates', 0);
        $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
    }

    public function test_reconciliation_compares_complete_registered_primary_metadata(): void
    {
        $asset = $this->mediaAsset();
        $bytes = str_repeat('m', (int) $asset->size_bytes);
        Cafe::query()->findOrFail($asset->cafe_id)->forceFill(['profile_media_id' => $asset->getKey()])->save();
        Storage::disk('media')->put($asset->object_key, $bytes);

        $report = app(MediaReconciliationService::class)->reconcile(100);

        $this->assertSame(1, $report['counts']['active_references_available']);
        $this->assertSame(0, $report['counts']['metadata_mismatches']);
    }

    public function test_orphan_first_seen_does_not_reset_and_unreferenced_ready_assets_receive_retention(): void
    {
        $clock = now();
        $this->travelTo($clock);
        $orphanKey = 'cafes/901/profile/'.(string) Str::ulid().'.webp';
        Storage::disk('media')->put($orphanKey, str_repeat('o', 13));
        app(MediaReconciliationService::class)->reconcile(100, true);
        $orphan = DB::table('media_cleanup_candidates')->where('object_key', $orphanKey)->first();
        $this->assertNotNull($orphan);

        $this->travel(8)->days();
        app(MediaReconciliationService::class)->reconcile(100, true);
        $orphan = DB::table('media_cleanup_candidates')->where('object_key', $orphanKey)->first();
        $this->assertSame($clock->toDateTimeString(), Carbon::parse($orphan->first_seen_at)->toDateTimeString());
        $this->assertSame($clock->copy()->addDays(7)->toDateTimeString(), Carbon::parse($orphan->eligible_after)->toDateTimeString());

        $unreferenced = $this->mediaAsset();
        Storage::disk('media')->put($unreferenced->object_key, str_repeat('u', 17));
        app(MediaReconciliationService::class)->reconcile(100, true);
        $candidate = DB::table('media_cleanup_candidates')->where('media_asset_id', $unreferenced->getKey())->first();
        $this->assertNotNull($candidate);

        $this->travel(8)->days();
        config(['media.cleanup.execution_enabled' => true]);
        $result = app(MediaCleanupService::class)->run(100, true);
        $unreferenced->refresh();
        $this->assertSame(MediaStatus::RETIRED, $unreferenced->status);
        $this->assertTrue(Storage::disk('media')->exists($unreferenced->object_key));
        $this->assertSame('retired_primary', DB::table('media_cleanup_candidates')->where('id', $candidate->id)->value('kind'));
        $this->assertContains('retired', array_column($result['items'], 'result'));

        $this->travel(31)->days();
        app(MediaReconciliationService::class)->reconcile(100, true);
        $candidate = DB::table('media_cleanup_candidates')->where('media_asset_id', $unreferenced->getKey())->first();
        $this->assertSame('observed', $candidate->state);
        $final = app(MediaCleanupService::class)->run(100, true);
        $this->assertGreaterThanOrEqual(17, $final['actual_reclaimed_bytes']);
        $this->assertFalse(Storage::disk('media')->exists($unreferenced->object_key));
        $this->assertDatabaseHas('media_assets', ['id' => $unreferenced->getKey()]);
    }

    public function test_staging_retention_observes_an_active_lease_and_never_deletes_it(): void
    {
        $operationId = (string) Str::ulid();
        $lease = MediaStagingLease::acquire($operationId);
        $key = 'processed/'.$operationId.'-primary.webp';
        Storage::disk('media-staging')->put($key, 'staging');
        try {
            app(MediaReconciliationService::class)->reconcile(100, true);
            $this->travel(2)->days();
            config(['media.cleanup.execution_enabled' => true]);
            $result = app(MediaCleanupService::class)->run(100, true);
            $this->assertSame(0, $result['actual_reclaimed_bytes']);
            $this->assertSame(1, $result['skip_reasons']['staging_operation_inflight']);
            $this->assertTrue(Storage::disk('media-staging')->exists($key));
        } finally {
            $lease->release(removeLockFile: true);
        }

        $cleaned = app(MediaCleanupService::class)->run(100, true);
        $this->assertSame(strlen('staging'), $cleaned['actual_reclaimed_bytes']);
        $this->assertFalse(Storage::disk('media-staging')->exists($key));
    }

    public function test_usage_is_bounded_and_quota_enforcement_remains_disabled(): void
    {
        $asset = $this->mediaAsset();
        Storage::disk('media')->put($asset->object_key, str_repeat('x', 23));
        config(['media.quota.enabled' => true, 'media.quota.default_bytes' => 100]);

        $report = app(MediaUsageService::class)->report(1);

        $this->assertSame(37, $report['registered_logical']['ready_primary_bytes']);
        $this->assertFalse($report['quota']['enforced']);
        $this->assertFalse($report['per_cafe'][0]['quota_enforced']);
        $this->assertSame(100, $report['per_cafe'][0]['configured_quota_bytes']);
        $this->assertSame(1, $report['bounded_physical_scan']['limit_per_disk']);
        $this->assertArrayHasKey('available_inodes', $report['capacity']);
    }

    public function test_local_commands_are_bounded_json_and_cleanup_is_dry_run_by_default(): void
    {
        $this->artisan('media:reconcile', ['--limit' => 1, '--json' => true])
            ->expectsOutputToContain('"mode": "read-only"')
            ->assertExitCode(0);
        $this->assertDatabaseCount('media_cleanup_candidates', 0);

        $this->artisan('media:cleanup', ['--limit' => 1, '--json' => true])
            ->expectsOutputToContain('"mode": "dry-run"')
            ->assertExitCode(0);
        $this->artisan('media:cleanup', ['--limit' => 1, '--execute' => true, '--json' => true])
            ->expectsOutputToContain('Execution is disabled by configuration')
            ->assertExitCode(1);
        $this->artisan('media:usage', ['--limit' => 1, '--json' => true])
            ->expectsOutputToContain('"enforced": false')
            ->assertExitCode(0);
    }

    public function test_reconciliation_cursors_allow_bounded_registry_and_filesystem_pages(): void
    {
        foreach (range(1, 3) as $index) {
            $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
            Storage::disk('media')->put($asset->object_key, 'retired-'.$index);
        }

        $first = app(MediaReconciliationService::class)->reconcile(1, true, assetOffset: 0);
        $second = app(MediaReconciliationService::class)->reconcile(1, true, assetOffset: $first['next_cursors']['asset_offset']);
        $third = app(MediaReconciliationService::class)->reconcile(1, true, assetOffset: $second['next_cursors']['asset_offset']);

        $this->assertSame(1, $first['limit']);
        $this->assertSame(1, $second['limit']);
        $this->assertSame(1, $third['limit']);
        $this->assertNull($third['next_cursors']['asset_offset']);
        $this->assertSame(3, DB::table('media_cleanup_candidates')->where('kind', 'retired_primary')->count());

        $filesystemFirst = app(MediaFilesystemScanner::class)->scan('media', 1, 0);
        $this->assertSame(1, count($filesystemFirst['files']));
        $this->assertNotNull($filesystemFirst['next_offset']);
        $filesystemNext = app(MediaFilesystemScanner::class)->scan('media', 1, $filesystemFirst['next_offset']);
        $this->assertSame(1, count($filesystemNext['files']));
        $this->assertNotSame($filesystemFirst['files'][0]['object_key'], $filesystemNext['files'][0]['object_key']);
    }

    public function test_reconciliation_processes_a_large_registry_in_bounded_pages(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->getKey()]);
        $timestamp = now();
        $rows = [];

        for ($index = 0; $index < 1000; $index++) {
            $mediaId = (string) Str::ulid();
            $rows[] = [
                'id' => $mediaId,
                'cafe_id' => $cafe->getKey(),
                'uploaded_by' => $owner->getKey(),
                'purpose' => MediaPurpose::CAFE_PROFILE->value,
                'disk' => 'media',
                'object_key' => "cafes/{$cafe->getKey()}/profile/{$mediaId}.webp",
                'mime_type' => 'image/webp',
                'size_bytes' => 1024,
                'width' => 640,
                'height' => 480,
                'status' => MediaStatus::READY->value,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];

            if (count($rows) === 100) {
                DB::table('media_assets')->insert($rows);
                $rows = [];
            }
        }

        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries++;
        });

        $startedAt = hrtime(true);
        $memoryBefore = memory_get_usage(true);
        $assetOffset = 0;
        $pages = 0;
        $processedAssets = 0;
        $maximumReportItems = 0;

        do {
            $report = app(MediaReconciliationService::class)->reconcile(100, assetOffset: $assetOffset);
            $processedAssets += $report['counts']['unreferenced_ready_assets'];
            $maximumReportItems = max($maximumReportItems, count($report['items']));
            $pages++;
            $assetOffset = $report['next_cursors']['asset_offset'];
        } while ($assetOffset !== null);

        $benchmark = [
            'assets' => 1000,
            'pages' => $pages,
            'rows_per_page' => 100,
            'maximum_report_items' => $maximumReportItems,
            'database_queries' => $queries,
            'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            'php_memory_delta_bytes' => max(0, memory_get_usage(true) - $memoryBefore),
            'php_peak_memory_bytes' => memory_get_peak_usage(true),
            'limit' => 100,
        ];
        fwrite(STDERR, 'MEDIA_LIFECYCLE_BENCHMARK '.json_encode($benchmark, JSON_UNESCAPED_SLASHES).PHP_EOL);

        $this->assertSame(10, $pages);
        $this->assertSame(1000, $processedAssets);
        $this->assertLessThanOrEqual(400, $maximumReportItems);
        $this->assertLessThan(150, $queries);
        $this->assertSame(0, DB::table('media_cleanup_candidates')->count());
    }

    public function test_symlinked_managed_media_is_reported_and_never_unlinked(): void
    {
        $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
        $target = $this->temporaryRoot.'/outside.webp';
        file_put_contents($target, 'outside-managed-root');
        $link = Storage::disk('media')->path($asset->object_key);
        mkdir(dirname($link), 0700, true);
        if (! symlink($target, $link)) {
            $this->markTestSkipped('Symlinks are not available in this test environment.');
        }

        app(MediaReconciliationService::class)->reconcile(100, true);
        config(['media.cleanup.execution_enabled' => true]);
        $result = app(MediaCleanupService::class)->run(100, true);

        $this->assertSame(0, $result['actual_reclaimed_bytes']);
        $this->assertSame(1, $result['skip_reasons']['symlink_or_path_escape']);
        $this->assertFileExists($target);
        $this->assertTrue(is_link($link));
    }

    public function test_cleanup_migration_refuses_to_drop_retained_observation_history(): void
    {
        $this->mediaAsset();
        DB::table('media_cleanup_candidates')->insert([
            'id' => (string) Str::ulid(),
            'disk' => 'media',
            'object_key' => 'cafes/901/profile/'.(string) Str::ulid().'.webp',
            'object_key_hash' => hash('sha256', 'candidate'),
            'kind' => 'orphan',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'eligible_after' => now()->addDays(7),
            'state' => 'observed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_12_18_083630_create_media_cleanup_tables.php');

        try {
            $migration->down();
            $this->fail('The cleanup migration must protect recorded lifecycle observations.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('refusing destructive rollback', $exception->getMessage());
            $this->assertTrue(Schema::hasTable('media_cleanup_candidates'));
        }
    }

    public function test_failed_deletion_is_retained_as_retryable_and_missing_files_are_idempotent(): void
    {
        $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
        Storage::disk('media')->put($asset->object_key, str_repeat('f', 37));
        app(MediaReconciliationService::class)->reconcile(100, true);
        $scanner = \Mockery::mock(MediaFilesystemScanner::class)->makePartial();
        $scanner->shouldReceive('delete')->once()->andReturn([
            'deleted' => false,
            'size_bytes' => 37,
            'reason' => 'filesystem_delete_failed',
        ]);
        config(['media.cleanup.execution_enabled' => true]);

        $failed = (new MediaCleanupService($scanner))->run(100, true);
        $this->assertSame(1, $failed['errors']);
        $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
        $candidate = DB::table('media_cleanup_candidates')->where('media_asset_id', $asset->getKey())->first();
        $this->assertSame('failed', $candidate->state);
        $this->assertSame('filesystem_delete_failed', $candidate->last_error_class);
        $this->assertDatabaseHas('media_cleanup_attempts', ['candidate_id' => $candidate->id, 'outcome' => 'failed']);

        Storage::disk('media')->delete($asset->object_key);
        $missing = app(MediaCleanupService::class)->run(100, true);
        $this->assertSame(1, $missing['missing_files']);
        $this->assertDatabaseHas('media_cleanup_candidates', ['id' => $candidate->id, 'state' => 'missing']);
        $this->assertDatabaseHas('media_assets', ['id' => $asset->getKey()]);
    }

    public function test_expired_claim_is_marked_interrupted_before_safe_retry(): void
    {
        $asset = $this->mediaAsset(retiredAt: now()->subDays(35));
        Storage::disk('media')->put($asset->object_key, str_repeat('r', 37));
        $candidateId = $this->cleanupCandidate($asset, now()->subDays(5));
        $oldToken = (string) Str::ulid();
        DB::table('media_cleanup_candidates')->where('id', $candidateId)->update([
            'state' => 'claimed',
            'claim_token' => $oldToken,
            'claimed_at' => now()->subHours(2),
            'claim_expires_at' => now()->subHour(),
        ]);
        DB::table('media_cleanup_attempts')->insert([
            'id' => (string) Str::ulid(),
            'run_id' => (string) Str::ulid(),
            'candidate_id' => $candidateId,
            'claim_token' => $oldToken,
            'outcome' => 'started',
            'started_at' => now()->subHours(2),
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ]);
        config(['media.cleanup.execution_enabled' => true]);

        $result = app(MediaCleanupService::class)->run(100, true);

        $this->assertSame(37, $result['actual_reclaimed_bytes']);
        $this->assertDatabaseHas('media_cleanup_attempts', ['candidate_id' => $candidateId, 'claim_token' => $oldToken, 'outcome' => 'interrupted']);
        $this->assertDatabaseHas('media_cleanup_attempts', ['candidate_id' => $candidateId, 'outcome' => 'deleted']);
        $this->assertDatabaseHas('media_cleanup_candidates', ['id' => $candidateId, 'state' => 'deleted']);
    }

    private function mediaAsset(?Carbon $retiredAt = null): MediaAsset
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->getKey()]);
        $mediaId = (string) Str::ulid();
        $asset = MediaAsset::query()->create([
            'id' => $mediaId,
            'cafe_id' => $cafe->getKey(),
            'uploaded_by' => $owner->getKey(),
            'purpose' => MediaPurpose::CAFE_PROFILE,
            'disk' => 'media',
            'object_key' => "cafes/{$cafe->getKey()}/profile/{$mediaId}.webp",
            'mime_type' => 'image/webp',
            'size_bytes' => 37,
            'width' => 120,
            'height' => 80,
            'status' => MediaStatus::READY,
        ]);
        if ($retiredAt !== null) {
            $asset->forceFill(['status' => MediaStatus::RETIRED, 'retired_at' => $retiredAt])->save();
        }

        return $asset;
    }

    private function cleanupCandidate(MediaAsset $asset, Carbon $eligibleAfter): string
    {
        $id = (string) Str::ulid();
        DB::table('media_cleanup_candidates')->insert([
            'id' => $id,
            'disk' => $asset->disk,
            'object_key' => $asset->object_key,
            'object_key_hash' => hash('sha256', $asset->object_key),
            'kind' => 'retired_primary',
            'cafe_id' => $asset->cafe_id,
            'media_asset_id' => $asset->getKey(),
            'size_bytes' => $asset->size_bytes,
            'first_seen_at' => $eligibleAfter->copy()->subDays(30),
            'last_seen_at' => now(),
            'eligible_after' => $eligibleAfter,
            'state' => 'observed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function deleteDisposableDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
