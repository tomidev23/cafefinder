<?php

namespace Tests\Feature;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\MediaCleanupService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class MediaCleanupConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    private string $temporaryRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryRoot = sys_get_temp_dir().'/cafefinder-media-cleanup-race-'.(string) Str::ulid();
        mkdir($this->temporaryRoot, 0700, true);
    }

    protected function setUpTraits(): array
    {
        if (config('database.default') === 'sqlite') {
            unset($this->traitsUsedByTest[DatabaseTruncation::class]);
        }

        return parent::setUpTraits();
    }

    public function test_concurrent_cleanup_workers_delete_a_candidate_once_and_keep_registry_history(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires an isolated disposable MariaDB/InnoDB database and pcntl.');
        }

        config([
            'media.disk' => 'media',
            'media.staging_disk' => 'media-staging',
            'media.cleanup_lock_path' => $this->temporaryRoot.'/cleanup-locks',
            'media.cleanup.execution_enabled' => true,
            'filesystems.disks.media.root' => $this->temporaryRoot.'/media',
            'filesystems.disks.media-staging.root' => $this->temporaryRoot.'/staging',
        ]);
        Storage::forgetDisk('media');
        Storage::forgetDisk('media-staging');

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
            'size_bytes' => 29,
            'width' => 100,
            'height' => 75,
            'status' => MediaStatus::RETIRED,
            'retired_at' => now()->subDays(35),
        ]);
        Storage::disk('media')->put($asset->object_key, str_repeat('x', 29));
        $candidateId = (string) Str::ulid();
        DB::table('media_cleanup_candidates')->insert([
            'id' => $candidateId,
            'disk' => 'media',
            'object_key' => $asset->object_key,
            'object_key_hash' => hash('sha256', $asset->object_key),
            'kind' => 'retired_primary',
            'cafe_id' => $cafe->getKey(),
            'media_asset_id' => $asset->getKey(),
            'size_bytes' => 29,
            'first_seen_at' => now()->subDays(35),
            'last_seen_at' => now(),
            'eligible_after' => now()->subDays(5),
            'state' => 'observed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resultPaths = [$this->temporaryRoot.'/worker-1.json', $this->temporaryRoot.'/worker-2.json'];
        $children = [];
        try {
            DB::disconnect();
            foreach ($resultPaths as $resultPath) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::disconnect();
                    try {
                        usleep(50_000);
                        $result = app(MediaCleanupService::class)->run(1, true);
                        file_put_contents($resultPath, (string) json_encode($result));
                    } catch (Throwable $exception) {
                        file_put_contents($resultPath, json_encode(['exception' => $exception::class]));
                    }
                    exit(0);
                }

                $children[] = $pid;
            }

            $this->waitForConcurrencyChildren($children);
            DB::disconnect();
            $results = array_map(fn (string $path): array => json_decode((string) file_get_contents($path), true), $resultPaths);
            $deletedCount = collect($results)->sum('actual_reclaimed_bytes');

            $this->assertSame(29, $deletedCount);
            $this->assertFalse(Storage::disk('media')->exists($asset->object_key));
            $this->assertDatabaseHas('media_cleanup_candidates', ['id' => $candidateId, 'state' => 'deleted']);
            $this->assertDatabaseCount('media_cleanup_attempts', 1);
            $this->assertDatabaseHas('media_cleanup_attempts', [
                'candidate_id' => $candidateId,
                'outcome' => 'deleted',
                'bytes_reclaimed' => 29,
            ]);
            $this->assertDatabaseHas('media_assets', ['id' => $asset->getKey(), 'status' => MediaStatus::RETIRED->value]);
        } finally {
            DB::disconnect();
            $this->deleteDisposableDirectory($this->temporaryRoot);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (DB::getDriverName() !== 'sqlite') {
                DB::disconnect();
                $this->truncateTablesForAllConnections();
            }
        } finally {
            $this->deleteDisposableDirectory($this->temporaryRoot);
            parent::tearDown();
        }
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
