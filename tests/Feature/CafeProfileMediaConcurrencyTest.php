<?php

namespace Tests\Feature;

use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CafeProfileMediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\IsolatedConcurrencyDatabase;
use Tests\TestCase;
use Throwable;

class CafeProfileMediaConcurrencyTest extends TestCase
{
    use IsolatedConcurrencyDatabase;

    public function test_concurrent_replacements_leave_one_current_asset_and_preserve_both_objects(): void
    {
        if (DB::getDriverName() !== 'mariadb' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires disposable MariaDB/InnoDB and pcntl.');
        }

        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->for($owner, 'owner')->create();
        $temporaryRoot = sys_get_temp_dir().'/cafefinder-media-race-'.(string) Str::ulid();
        mkdir($temporaryRoot, 0700, true);
        config([
            'media.disk' => 'media',
            'media.staging_disk' => 'media-staging',
            'filesystems.disks.media.root' => $temporaryRoot.'/media',
            'filesystems.disks.media-staging.root' => $temporaryRoot.'/staging',
        ]);
        Storage::forgetDisk('media');
        Storage::forgetDisk('media-staging');

        $uploads = [
            $this->createImageUpload($temporaryRoot, 'red'),
            $this->createImageUpload($temporaryRoot, 'brown'),
        ];
        $resultFiles = [$temporaryRoot.'/result-0', $temporaryRoot.'/result-1'];
        $children = [];

        try {
            DB::disconnect();
            foreach ($uploads as $index => $uploadPath) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::disconnect();
                    try {
                        usleep(50000);
                        $upload = new UploadedFile($uploadPath, 'profile.png', 'image/png', null, true);
                        $asset = app(CafeProfileMediaService::class)->replace($cafe, $owner, $upload);
                        file_put_contents($resultFiles[$index], 'ok:'.$asset->getKey());
                    } catch (Throwable $exception) {
                        file_put_contents($resultFiles[$index], $exception::class.': '.$exception->getMessage());
                    }
                    exit(0);
                }

                $children[] = $pid;
            }

            $this->waitForConcurrencyChildren($children);
            DB::disconnect();

            $results = array_map('file_get_contents', $resultFiles);
            $this->assertCount(2, array_filter($results, fn ($result): bool => is_string($result) && str_starts_with($result, 'ok:')));

            $cafe->refresh();
            $assets = MediaAsset::query()->where('cafe_id', $cafe->id)->orderBy('created_at')->get();
            $this->assertCount(2, $assets);
            $this->assertSame(1, $assets->where('status', MediaStatus::READY)->count());
            $this->assertSame(1, $assets->where('status', MediaStatus::RETIRED)->count());
            $this->assertSame($assets->where('status', MediaStatus::READY)->first()->getKey(), $cafe->profile_media_id);
            $this->assertSame($cafe->profile_media_id, $assets->where('status', MediaStatus::RETIRED)->first()->replaced_by_id);
            foreach ($assets as $asset) {
                $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            }
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        } finally {
            DB::disconnect();
            foreach ([...$uploads, ...$resultFiles] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            $this->deleteDirectory($temporaryRoot);
        }
    }

    private function createImageUpload(string $directory, string $color): string
    {
        $path = $directory.'/upload-'.$color.'.png';
        $image = imagecreatetruecolor(32, 24);
        $background = $color === 'red'
            ? imagecolorallocate($image, 180, 20, 20)
            : imagecolorallocate($image, 70, 40, 20);
        imagefill($image, 0, 0, $background);
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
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
