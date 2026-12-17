<?php

namespace Tests\Feature;

use App\Enums\CafePromotionStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\CafePromotionMediaService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class CafePromotionMediaConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    protected function setUpTraits(): array
    {
        if (config('database.default') === 'sqlite') {
            unset($this->traitsUsedByTest[DatabaseTruncation::class]);
        }

        return parent::setUpTraits();
    }

    protected function tearDown(): void
    {
        try {
            if (DB::getDriverName() !== 'sqlite') {
                DB::disconnect();
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_replacements_leave_one_ready_reference_and_preserve_every_object(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        [$owner, , $promotion, $temporaryRoot] = $this->ownerPromotionWithStorage();
        $this->replaceOnce($owner, $promotion, $temporaryRoot, 'initial');
        $promotion->refresh();
        $initialAsset = MediaAsset::query()->findOrFail($promotion->media_asset_id);
        $uploads = [
            $this->createImageUpload($temporaryRoot, 'first'),
            $this->createImageUpload($temporaryRoot, 'second'),
        ];
        $results = [$temporaryRoot.'/result-0', $temporaryRoot.'/result-1'];
        $children = [];

        try {
            DB::disconnect();
            foreach ($uploads as $index => $uploadPath) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::disconnect();
                    try {
                        usleep(50000);
                        $upload = new UploadedFile($uploadPath, 'promotion.png', 'image/png', null, true);
                        $asset = app(CafePromotionMediaService::class)->replace($promotion, $owner, $upload);
                        file_put_contents($results[$index], 'ok:'.$asset->getKey());
                    } catch (Throwable $exception) {
                        file_put_contents($results[$index], $exception::class.': '.$exception->getMessage());
                    }
                    exit(0);
                }

                $children[] = $pid;
            }

            $this->waitForConcurrencyChildren($children);
            DB::disconnect();

            $messages = array_map('file_get_contents', $results);
            $this->assertCount(2, array_filter($messages, fn ($message): bool => is_string($message) && str_starts_with($message, 'ok:')));
            $promotion->refresh();
            $assets = MediaAsset::query()->where('cafe_id', $promotion->cafe_id)->where('purpose', MediaPurpose::PROMOTION)->get();
            $this->assertCount(3, $assets);
            $this->assertSame(1, $assets->where('status', MediaStatus::READY)->count());
            $this->assertSame(2, $assets->where('status', MediaStatus::RETIRED)->count());
            $this->assertSame($assets->where('status', MediaStatus::READY)->first()->getKey(), $promotion->media_asset_id);
            $this->assertSame(MediaStatus::RETIRED, $initialAsset->fresh()->status);
            foreach ($assets as $asset) {
                $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            }
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        } finally {
            DB::disconnect();
            $this->cleanup($temporaryRoot, [...$uploads, ...$results]);
        }
    }

    public function test_concurrent_replacement_and_removal_leave_a_consistent_current_pointer(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        [$owner, , $promotion, $temporaryRoot] = $this->ownerPromotionWithStorage();
        $this->replaceOnce($owner, $promotion, $temporaryRoot, 'initial');
        $promotion->refresh();
        $replacementPath = $this->createImageUpload($temporaryRoot, 'replacement');
        $results = [$temporaryRoot.'/remove-result', $temporaryRoot.'/replace-result'];
        $children = [];

        try {
            DB::disconnect();
            foreach (['remove', 'replace'] as $index => $operation) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::disconnect();
                    try {
                        usleep(50000);
                        if ($operation === 'remove') {
                            app(CafePromotionMediaService::class)->remove($promotion, $owner);
                            file_put_contents($results[$index], 'ok:removed');
                        } else {
                            $upload = new UploadedFile($replacementPath, 'replacement.png', 'image/png', null, true);
                            $asset = app(CafePromotionMediaService::class)->replace($promotion, $owner, $upload);
                            file_put_contents($results[$index], 'ok:'.$asset->getKey());
                        }
                    } catch (Throwable $exception) {
                        file_put_contents($results[$index], $exception::class.': '.$exception->getMessage());
                    }
                    exit(0);
                }

                $children[] = $pid;
            }

            $this->waitForConcurrencyChildren($children);
            DB::disconnect();

            foreach ($results as $resultPath) {
                $this->assertStringStartsWith('ok:', (string) file_get_contents($resultPath));
            }
            $promotion->refresh();
            $assets = MediaAsset::query()->where('cafe_id', $promotion->cafe_id)->where('purpose', MediaPurpose::PROMOTION)->get();
            $currentAssets = $assets->where('status', MediaStatus::READY);
            $this->assertLessThanOrEqual(1, $currentAssets->count());

            if ($promotion->media_asset_id === null) {
                $this->assertSame(0, $currentAssets->count());
                $this->assertSame(2, $assets->where('status', MediaStatus::RETIRED)->count());
            } else {
                $this->assertSame(1, $currentAssets->count());
                $this->assertSame($promotion->media_asset_id, $currentAssets->first()->getKey());
                $this->assertSame(1, $assets->where('status', MediaStatus::RETIRED)->count());
            }

            foreach ($assets as $asset) {
                $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            }
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        } finally {
            DB::disconnect();
            $this->cleanup($temporaryRoot, [$replacementPath, ...$results]);
        }
    }

    /** @return array{User, Cafe, CafePromotion, string} */
    private function ownerPromotionWithStorage(): array
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'email_verified_at' => now(),
            'deactivated_at' => null,
        ]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => 'approved',
            'archived_at' => null,
            'suspended_at' => null,
        ]);
        $promotion = CafePromotion::factory()->create([
            'cafe_id' => $cafe->id,
            'created_by' => $owner->id,
            'status' => CafePromotionStatus::DRAFT,
        ]);
        $temporaryRoot = sys_get_temp_dir().'/cafefinder-promotion-media-race-'.(string) Str::ulid();
        mkdir($temporaryRoot, 0700, true);
        config([
            'media.disk' => 'media',
            'media.staging_disk' => 'media-staging',
            'filesystems.disks.media.root' => $temporaryRoot.'/media',
            'filesystems.disks.media-staging.root' => $temporaryRoot.'/staging',
        ]);
        Storage::forgetDisk('media');
        Storage::forgetDisk('media-staging');

        return [$owner, $cafe, $promotion, $temporaryRoot];
    }

    private function replaceOnce(User $owner, CafePromotion $promotion, string $temporaryRoot, string $name): void
    {
        $path = $this->createImageUpload($temporaryRoot, $name);
        try {
            app(CafePromotionMediaService::class)->replace(
                $promotion,
                $owner,
                new UploadedFile($path, $name.'.png', 'image/png', null, true),
            );
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function createImageUpload(string $directory, string $name): string
    {
        $path = $directory.'/'.$name.'.png';
        $image = imagecreatetruecolor(32, 24);
        if (! $image instanceof \GdImage) {
            throw new \RuntimeException('Could not create a disposable promotion image fixture.');
        }
        $background = imagecolorallocate($image, 86, 49, 31);
        imagefill($image, 0, 0, $background);
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    /** @param list<string> $files */
    private function cleanup(string $directory, array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->deleteDirectory($directory);
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
