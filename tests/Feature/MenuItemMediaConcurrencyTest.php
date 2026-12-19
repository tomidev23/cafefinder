<?php

namespace Tests\Feature;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\MenuItemMediaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class MenuItemMediaConcurrencyTest extends TestCase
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

    public function test_concurrent_menu_replacements_and_removal_leave_consistent_references_and_preserve_objects(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        [$owner, $cafe, $menuItemId, $temporaryRoot] = $this->menuItemWithStorage();
        $this->replaceOnce($owner, $menuItemId, $temporaryRoot, 'initial');
        $uploadPaths = [
            $this->createImageUpload($temporaryRoot, 'first'),
            $this->createImageUpload($temporaryRoot, 'second'),
            $this->createImageUpload($temporaryRoot, 'remove-race'),
        ];
        $resultPaths = [$temporaryRoot.'/result-0', $temporaryRoot.'/result-1', $temporaryRoot.'/result-2'];
        $children = [];

        try {
            DB::disconnect();
            foreach (['replace', 'replace', 'remove'] as $index => $operation) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::disconnect();
                    try {
                        usleep(50000);
                        if ($operation === 'remove') {
                            app(MenuItemMediaService::class)->remove($owner, $menuItemId);
                            file_put_contents($resultPaths[$index], 'ok:removed');
                        } else {
                            $upload = new UploadedFile($uploadPaths[$index], 'menu.png', 'image/png', null, true);
                            $asset = app(MenuItemMediaService::class)->replace($owner, $menuItemId, $upload);
                            file_put_contents($resultPaths[$index], 'ok:'.$asset->getKey());
                        }
                    } catch (Throwable $exception) {
                        file_put_contents($resultPaths[$index], $exception::class.': '.$exception->getMessage());
                    }
                    exit(0);
                }

                $children[] = $pid;
            }

            $this->waitForConcurrencyChildren($children);
            DB::disconnect();
            $this->assertCount(3, array_filter(array_map('file_get_contents', $resultPaths), fn ($result): bool => is_string($result) && str_starts_with($result, 'ok:')));

            $menuItem = DB::table('menu_items')->where('id', $menuItemId)->first();
            $assets = MediaAsset::query()->where('cafe_id', $cafe->id)->where('purpose', MediaPurpose::MENU_ITEM)->get();
            $current = $assets->where('status', MediaStatus::READY);
            $retired = $assets->where('status', MediaStatus::RETIRED);
            $this->assertLessThanOrEqual(1, $current->count());
            if ($menuItem->image_media_id === null) {
                $this->assertSame(0, $current->count());
            } else {
                $this->assertSame(1, $current->count());
                $this->assertSame($menuItem->image_media_id, $current->first()->getKey());
            }
            $this->assertCount(3, $assets);
            $this->assertSame($menuItem->image_media_id === null ? 3 : 2, $retired->count());
            foreach ($assets as $asset) {
                $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            }
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        } finally {
            DB::disconnect();
            $this->cleanup($temporaryRoot, [...$uploadPaths, ...$resultPaths]);
        }
    }

    public function test_concurrent_replacement_and_menu_archive_never_leave_a_retired_current_asset(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        [$owner, $cafe, $menuItemId, $temporaryRoot] = $this->menuItemWithStorage();
        $this->replaceOnce($owner, $menuItemId, $temporaryRoot, 'initial');
        $previousId = DB::table('menu_items')->where('id', $menuItemId)->value('image_media_id');
        $uploadPath = $this->createImageUpload($temporaryRoot, 'replacement');
        $resultPaths = [$temporaryRoot.'/archive-result', $temporaryRoot.'/replace-result'];
        $children = [];

        try {
            DB::disconnect();
            foreach (['archive', 'replace'] as $index => $operation) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::disconnect();
                    try {
                        usleep(50000);
                        if ($operation === 'archive') {
                            DB::transaction(function () use ($menuItemId, $cafe): void {
                                DB::table('menu_items')
                                    ->where('id', $menuItemId)
                                    ->where('cafe_id', $cafe->id)
                                    ->lockForUpdate()
                                    ->first();
                                DB::table('menu_items')->where('id', $menuItemId)->update([
                                    'archived_at' => now(),
                                    'updated_at' => now(),
                                ]);
                            });
                            file_put_contents($resultPaths[$index], 'ok:archived');
                        } else {
                            $upload = new UploadedFile($uploadPath, 'menu.png', 'image/png', null, true);
                            $asset = app(MenuItemMediaService::class)->replace($owner, $menuItemId, $upload);
                            file_put_contents($resultPaths[$index], 'ok:'.$asset->getKey());
                        }
                    } catch (Throwable $exception) {
                        file_put_contents($resultPaths[$index], $exception::class.': '.$exception->getMessage());
                    }
                    exit(0);
                }

                $children[] = $pid;
            }

            $this->waitForConcurrencyChildren($children);
            DB::disconnect();
            $this->assertStringStartsWith('ok:archived', (string) file_get_contents($resultPaths[0]));
            $replaceResult = (string) file_get_contents($resultPaths[1]);
            $this->assertTrue(
                str_starts_with($replaceResult, 'ok:') || str_starts_with($replaceResult, ModelNotFoundException::class),
                'The replacement either commits before archive or is rejected after the item is archived: '.$replaceResult,
            );

            $menuItem = DB::table('menu_items')->where('id', $menuItemId)->first();
            $this->assertNotNull($menuItem->archived_at);
            $assets = MediaAsset::query()->where('cafe_id', $cafe->id)->where('purpose', MediaPurpose::MENU_ITEM)->get();
            if ($menuItem->image_media_id === null) {
                $this->assertSame(0, $assets->where('status', MediaStatus::READY)->count());
            } else {
                $currentAsset = $assets->firstWhere('id', $menuItem->image_media_id);
                $this->assertNotNull($currentAsset);
                $this->assertSame(MediaStatus::READY, $currentAsset->status);
                $this->assertSame(1, $assets->where('status', MediaStatus::READY)->count());
            }
            $previousAsset = MediaAsset::query()->findOrFail($previousId);
            $this->assertContains($previousAsset->status, [MediaStatus::READY, MediaStatus::RETIRED]);
            foreach ($assets as $asset) {
                $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            }
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        } finally {
            DB::disconnect();
            $this->cleanup($temporaryRoot, [$uploadPath, ...$resultPaths]);
        }
    }

    /** @return array{User, Cafe, int, string} */
    private function menuItemWithStorage(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create(['archived_at' => null, 'suspended_at' => null]);
        $now = now();
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Minuman',
            'slug' => 'minuman-'.Str::lower(Str::random(8)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $menuItemId = (int) DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => 'Kopi Race Test',
            'description' => null,
            'price' => 22000,
            'image' => '/images/cafe-placeholder.svg',
            'in_stock' => true,
            'barista_recommendation' => false,
            'serving_temperature' => 'hot',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $temporaryRoot = sys_get_temp_dir().'/cafefinder-menu-media-race-'.(string) Str::ulid();
        mkdir($temporaryRoot, 0700, true);
        config([
            'media.disk' => 'media',
            'media.staging_disk' => 'media-staging',
            'filesystems.disks.media.root' => $temporaryRoot.'/media',
            'filesystems.disks.media-staging.root' => $temporaryRoot.'/staging',
        ]);
        Storage::forgetDisk('media');
        Storage::forgetDisk('media-staging');

        return [$owner, $cafe, $menuItemId, $temporaryRoot];
    }

    private function replaceOnce(User $owner, int $menuItemId, string $temporaryRoot, string $name): void
    {
        $path = $this->createImageUpload($temporaryRoot, $name);
        try {
            app(MenuItemMediaService::class)->replace(
                $owner,
                $menuItemId,
                new UploadedFile($path, $name.'.png', 'image/png', UPLOAD_ERR_OK, true),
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
