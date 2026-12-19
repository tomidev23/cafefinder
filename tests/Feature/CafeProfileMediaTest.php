<?php

namespace Tests\Feature;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CafeProfileMediaTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temporaryFiles = [];

    private string $temporaryStorageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryStorageRoot = sys_get_temp_dir().'/cafefinder-media-'.(string) Str::ulid();
        mkdir($this->temporaryStorageRoot, 0700, true);

        config([
            'media.disk' => 'media',
            'media.staging_disk' => 'media-staging',
            'filesystems.disks.media.root' => $this->temporaryStorageRoot.'/media',
            'filesystems.disks.media-staging.root' => $this->temporaryStorageRoot.'/staging',
        ]);
        Storage::forgetDisk('media');
        Storage::forgetDisk('media-staging');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $temporaryFile) {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        $this->deleteDirectory($this->temporaryStorageRoot);

        parent::tearDown();
    }

    public function test_jpeg_png_and_webp_uploads_are_reencoded_to_webp_and_delivered_from_the_private_disk(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();

        foreach (['jpeg', 'png', 'webp'] as $format) {
            $response = $this->actingAs($owner)->post(route('owner.cafe.update'), [
                '_method' => 'patch',
                ...$this->profileAttributes(),
                'image' => $this->uploadedImage($format, 100, 60),
            ]);

            $response->assertRedirect();
            $response->assertSessionDoesntHaveErrors();

            $cafe->refresh();
            $asset = MediaAsset::query()->whereKey($cafe->profile_media_id)->firstOrFail();
            $this->assertSame($cafe->id, $asset->cafe_id);
            $this->assertSame($owner->id, $asset->uploaded_by);
            $this->assertSame(MediaPurpose::CAFE_PROFILE, $asset->purpose);
            $this->assertSame(MediaStatus::READY, $asset->status);
            $this->assertSame('image/webp', $asset->mime_type);
            $this->assertStringStartsWith("cafes/{$cafe->id}/profile/", $asset->object_key);
            $this->assertStringEndsWith('.webp', $asset->object_key);
            $this->assertFalse(Storage::disk('public')->exists($asset->object_key));
            $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            $this->assertSame($asset->size_bytes, Storage::disk('media')->size($asset->object_key));

            $delivery = $this->get($cafe->image);
            $delivery->assertOk()
                ->assertHeader('Content-Type', 'image/webp')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
            $this->assertStringStartsWith('RIFF', $delivery->streamedContent());
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        }
    }

    public function test_image_processing_resizes_without_upscaling_and_strips_metadata(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $largeImage = $this->uploadedImage('jpeg', 4000, 1000);

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $largeImage,
        ])->assertRedirect();

        $asset = MediaAsset::query()->whereKey($cafe->fresh()->profile_media_id)->firstOrFail();
        $this->assertSame(1280, $asset->width);
        $this->assertSame(320, $asset->height);
        $output = Storage::disk('media')->get($asset->object_key);
        $this->assertStringNotContainsString('Exif', $output);

        $smallImage = $this->uploadedImage('jpeg', 80, 60);
        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $smallImage,
        ])->assertRedirect();

        $asset = MediaAsset::query()->whereKey($cafe->fresh()->profile_media_id)->firstOrFail();
        $this->assertSame(80, $asset->width);
        $this->assertSame(60, $asset->height);
    }

    public function test_transparency_is_preserved_in_processed_webp(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $image = $this->uploadedImage('png', 20, 20, transparent: true);

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $image,
        ])->assertRedirect();

        $asset = MediaAsset::query()->whereKey($cafe->fresh()->profile_media_id)->firstOrFail();
        $decoded = imagecreatefromstring(Storage::disk('media')->get($asset->object_key));
        $this->assertInstanceOf(\GdImage::class, $decoded);
        $alpha = (imagecolorat($decoded, 0, 0) >> 24) & 0x7F;
        $this->assertGreaterThanOrEqual(120, $alpha);
        imagedestroy($decoded);
    }

    public function test_jpeg_orientation_metadata_is_applied_and_removed_during_reencoding(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $image = $this->uploadedJpegWithOrientation(40, 20, 6);

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $image,
        ])->assertRedirect();

        $asset = MediaAsset::query()->whereKey($cafe->fresh()->profile_media_id)->firstOrFail();
        $this->assertSame(20, $asset->width);
        $this->assertSame(40, $asset->height);
        $this->assertStringNotContainsString('Exif', Storage::disk('media')->get($asset->object_key));
    }

    public function test_replacement_is_atomic_and_retired_media_is_preserved_but_not_delivered(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $cafe->refresh();
        $old = MediaAsset::query()->whereKey($cafe->profile_media_id)->firstOrFail();
        $oldUrl = $cafe->image;

        $this->upload($owner, 'png');
        $cafe->refresh();
        $new = MediaAsset::query()->whereKey($cafe->profile_media_id)->firstOrFail();
        $old->refresh();

        $this->assertNotSame($old->getKey(), $new->getKey());
        $this->assertSame(MediaStatus::RETIRED, $old->status);
        $this->assertSame($new->getKey(), $old->replaced_by_id);
        $this->assertNotNull($old->retired_at);
        $this->assertTrue(Storage::disk('media')->exists($old->object_key));
        $this->get($oldUrl)->assertNotFound();
        $this->get($cafe->image)->assertOk();
    }

    public function test_database_tenant_constraint_rejects_another_cafes_media_pointer(): void
    {
        [$owner, $firstCafe] = $this->ownerAndCafe();
        [, $secondCafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $assetId = $firstCafe->fresh()->profile_media_id;

        try {
            DB::table('cafes')->where('id', $secondCafe->id)->update(['profile_media_id' => $assetId]);
            $this->fail('The composite tenant foreign key should reject a cross-cafe media reference.');
        } catch (QueryException) {
            $this->assertNull($secondCafe->fresh()->profile_media_id);
        }
    }

    public function test_database_restricts_deletion_of_referenced_media_history(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $assetId = $cafe->fresh()->profile_media_id;

        try {
            DB::table('media_assets')->where('id', $assetId)->delete();
            $this->fail('Current and historical media references must prevent destructive deletion.');
        } catch (QueryException) {
            $this->assertDatabaseHas('media_assets', ['id' => $assetId]);
        }
    }

    public function test_media_migration_refuses_rollback_when_history_exists(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        MediaAsset::query()->create([
            'cafe_id' => $cafe->id,
            'uploaded_by' => $owner->id,
            'purpose' => MediaPurpose::CAFE_PROFILE,
            'disk' => 'media',
            'object_key' => 'cafes/'.$cafe->id.'/profile/'.(string) Str::ulid().'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 12,
            'width' => 2,
            'height' => 2,
            'status' => MediaStatus::READY,
        ]);

        $migration = require database_path('migrations/2026_12_17_062555_create_media_assets_table.php');

        try {
            $migration->down();
            $this->fail('Media history must not be dropped by migration rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Media asset history exists', $exception->getMessage());
            $this->assertDatabaseHas('media_assets', ['cafe_id' => $cafe->id]);
        }
    }

    public function test_legacy_image_url_remains_readable_and_cannot_be_replaced_with_an_arbitrary_url(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe(['image' => 'https://legacy.example/cafe.jpg']);

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image_url' => $cafe->image,
        ])->assertRedirect();

        $this->assertSame('https://legacy.example/cafe.jpg', $cafe->fresh()->image);
        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image_url' => 'http://127.0.0.1/private-image',
        ])->assertSessionHasErrors('image_url');
        $this->assertSame('https://legacy.example/cafe.jpg', $cafe->fresh()->image);
    }

    public function test_public_delivery_preserves_existing_visibility_and_current_pointer_boundaries(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $currentUrl = $cafe->fresh()->image;

        $this->actingAs($owner)->get($currentUrl)->assertOk();
        $visitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($visitor)->get($currentUrl)->assertOk();

        $cafe->forceFill(['verification_status' => 'pending'])->save();
        $this->actingAs($visitor)->get($currentUrl)->assertNotFound();
        $this->actingAs($owner)->get($currentUrl)->assertOk();

        $cafe->forceFill(['verification_status' => 'approved', 'suspended_at' => now()])->save();
        $this->actingAs($visitor)->get($currentUrl)->assertNotFound();
        $this->actingAs($owner)->get($currentUrl)->assertOk();
    }

    public function test_upload_fails_closed_when_media_storage_disk_is_not_private(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $previousImage = $cafe->image;
        config(['media.disk' => 'public']);

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $this->uploadedImage('jpeg', 40, 30),
        ])->assertSessionHasErrors('image');

        $this->assertNull($cafe->fresh()->profile_media_id);
        $this->assertSame($previousImage, $cafe->fresh()->image);
        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_oversized_dimensions_pixels_unsupported_malformed_and_mime_spoofed_images_are_rejected(): void
    {
        $oversized = $this->uploadedBytes(
            $this->imageBytes('jpeg', 20, 20).str_repeat('x', (2 * 1024 * 1024) + 1),
            'oversized.jpg',
            'image/jpeg',
        );
        $tooWide = $this->uploadedImage('jpeg', 4097, 1);
        $tooManyPixels = $this->uploadedImage('jpeg', 2001, 2000);
        $svg = $this->uploadedBytes('<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'image.svg', 'image/svg+xml');
        $malformed = $this->uploadedBytes("\xff\xd8not-a-jpeg", 'malformed.jpg', 'image/jpeg');
        $spoofedMime = $this->uploadedImage('jpeg', 50, 40, clientMime: 'text/plain');

        foreach ([$oversized, $tooWide, $tooManyPixels, $svg, $malformed, $spoofedMime] as $upload) {
            [$owner] = $this->ownerAndCafe();
            $response = $this->actingAs($owner)->post(route('owner.cafe.update'), [
                '_method' => 'patch',
                ...$this->profileAttributes(),
                'image' => $upload,
            ]);
            $response->assertSessionHasErrors('image');
        }

        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_gif_and_animated_png_and_webp_are_rejected(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $gif = $this->uploadedGif(20, 20);
        $animatedPng = $this->injectAnimatedPngChunk($this->imageBytes('png', 20, 20));
        $animatedWebp = $this->injectAnimatedWebpChunk($this->imageBytes('webp', 20, 20));

        foreach ([
            $gif,
            $this->uploadedBytes($animatedPng, 'animated.png', 'image/png'),
            $this->uploadedBytes($animatedWebp, 'animated.webp', 'image/webp'),
        ] as $upload) {
            $this->actingAs($owner)->post(route('owner.cafe.update'), [
                '_method' => 'patch',
                ...$this->profileAttributes(),
                'image' => $upload,
            ])->assertSessionHasErrors('image');
        }

        $this->assertNull($cafe->fresh()->profile_media_id);
        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_executable_and_client_supplied_storage_paths_are_rejected(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $executable = $this->uploadedBytes('<?php echo "not an image";', 'payload.jpg', 'image/jpeg');

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $executable,
        ])->assertSessionHasErrors('image');

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $this->uploadedImage('jpeg', 20, 20),
            'object_key' => '../other-tenant/secret.webp',
        ])->assertSessionHasErrors('object_key');

        $this->assertNull($cafe->fresh()->profile_media_id);
        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_jpeg_polyglot_trailing_executable_data_is_rejected_before_storage(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $polyglot = $this->uploadedBytes(
            $this->imageBytes('jpeg', 20, 20).'<?php echo "payload"; ?>',
            'polyglot.jpg',
            'image/jpeg',
        );

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $polyglot,
        ])->assertSessionHasErrors('image');

        $this->assertNull($cafe->fresh()->profile_media_id);
        $this->assertDatabaseCount('media_assets', 0);
        $this->assertSame([], Storage::disk('media')->allFiles());
    }

    public function test_failed_storage_write_preserves_the_existing_reference_and_cleans_private_staging(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $cafe->refresh();
        $previousAsset = $cafe->profile_media_id;
        $previousImage = $cafe->image;

        $blockingFile = $this->temporaryStorageRoot.'/not-a-directory';
        file_put_contents($blockingFile, 'disposable');
        config(['filesystems.disks.media.root' => $blockingFile.'/media']);
        Storage::forgetDisk('media');

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $this->uploadedImage('png', 40, 30),
        ])->assertSessionHasErrors('image');

        $this->assertSame($previousAsset, $cafe->fresh()->profile_media_id);
        $this->assertSame($previousImage, $cafe->fresh()->image);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_failed_database_replacement_compensates_only_an_unreferenced_new_object(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $previousAssetId = $cafe->fresh()->profile_media_id;
        $eventName = 'eloquent.creating: '.MediaAsset::class;
        Event::listen($eventName, static function (): void {
            throw new RuntimeException('Disposable database failure.');
        });

        try {
            $this->actingAs($owner)->post(route('owner.cafe.update'), [
                '_method' => 'patch',
                ...$this->profileAttributes(),
                'image' => $this->uploadedImage('png', 40, 30),
            ])->assertSessionHasErrors('image');
        } finally {
            Event::forget($eventName);
        }

        $cafe->refresh();
        $this->assertSame($previousAssetId, $cafe->profile_media_id);
        $this->assertSame(1, MediaAsset::query()->count());
        $this->assertCount(1, Storage::disk('media')->allFiles());
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_public_delivery_requires_the_asset_to_be_the_current_ready_profile_media(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $asset = MediaAsset::query()->firstOrFail();
        $url = $cafe->fresh()->image;

        DB::table('cafes')->where('id', $cafe->id)->update(['profile_media_id' => null]);
        DB::table('media_assets')->where('id', $asset->getKey())->update([
            'status' => MediaStatus::RETIRED->value,
            'retired_at' => now(),
        ]);
        $this->get($url)->assertNotFound();
    }

    public function test_media_object_key_and_tenant_identity_are_immutable(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $this->upload($owner, 'jpeg');
        $asset = MediaAsset::query()->whereKey($cafe->fresh()->profile_media_id)->firstOrFail();

        $this->expectException(\LogicException::class);
        $asset->forceFill(['object_key' => '../other-tenant/profile.webp'])->save();
    }

    public function test_visitor_cashier_admin_unverified_and_deactivated_owner_cannot_upload(): void
    {
        [$owner] = $this->ownerAndCafe();
        $payload = fn () => [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $this->uploadedImage('jpeg', 20, 20),
        ];

        $this->actingAs(User::factory()->create(['role' => 'visitor']))
            ->post(route('owner.cafe.update'), $payload())
            ->assertForbidden();
        $this->assertDatabaseCount('media_assets', 0);

        $this->actingAs(User::factory()->create(['role' => 'cashier']))
            ->post(route('owner.cafe.update'), $payload());
        $this->assertDatabaseCount('media_assets', 0);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('owner.cafe.update'), $payload());
        $this->assertDatabaseCount('media_assets', 0);

        $this->actingAs(User::factory()->unverified()->create(['role' => 'owner']))
            ->post(route('owner.cafe.update'), $payload())
            ->assertRedirect();
        $this->assertDatabaseCount('media_assets', 0);

        $owner->forceFill(['deactivated_at' => now()])->save();
        $this->actingAs($owner)->post(route('owner.cafe.update'), $payload())->assertRedirect();
        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_profile_upload_rate_limit_is_scoped_to_upload_attempts(): void
    {
        [$owner] = $this->ownerAndCafe();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($owner)->post(route('owner.cafe.update'), [
                '_method' => 'patch',
                ...$this->profileAttributes(),
                'image' => $this->uploadedImage('jpeg', 12, 12),
            ])->assertRedirect();
        }

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $this->uploadedImage('jpeg', 12, 12),
        ])->assertTooManyRequests();

        for ($attempt = 6; $attempt <= 20; $attempt++) {
            [$differentOwner] = $this->ownerAndCafe();
            $this->actingAs($differentOwner)->post(route('owner.cafe.update'), [
                '_method' => 'patch',
                ...$this->profileAttributes(),
                'image' => $this->uploadedImage('jpeg', 12, 12),
            ])->assertRedirect();
        }

        [$ipLimitedOwner] = $this->ownerAndCafe();
        $this->actingAs($ipLimitedOwner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $this->uploadedImage('jpeg', 12, 12),
        ])->assertTooManyRequests();
    }

    public function test_processing_boundary_benchmark_stays_below_configured_php_memory_limit(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $boundaryImage = $this->uploadedImage('jpeg', 4000, 1000);
        $processorMeasurement = $this->measureNativeGdResidentMemory($boundaryImage);
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage(false);
        $startedAt = hrtime(true);

        $this->upload($owner, 'jpeg', $boundaryImage);

        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
        $peakAdditionalBytes = max(0, memory_get_peak_usage(false) - $memoryBefore);
        $asset = MediaAsset::query()->whereKey($cafe->fresh()->profile_media_id)->firstOrFail();
        $benchmark = [
            'input_bytes' => $boundaryImage->getSize(),
            'output_bytes' => $asset->size_bytes,
            'input_dimensions' => '4000x1000',
            'output_dimensions' => $asset->width.'x'.$asset->height,
            'processing_ms' => round($elapsedMilliseconds, 2),
            'peak_additional_bytes' => $peakAdditionalBytes,
            ...$processorMeasurement,
            'memory_limit' => ini_get('memory_limit'),
        ];

        fwrite(STDOUT, 'MEDIA_PROCESSING_BENCHMARK '.json_encode($benchmark, JSON_THROW_ON_ERROR).PHP_EOL);
        $this->assertSame(1280, $asset->width);
        $this->assertLessThan(128 * 1024 * 1024, $peakAdditionalBytes);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    /** @return array{processor_peak_rss_additional_bytes: int|null, processor_elapsed_ms: float} */
    private function measureNativeGdResidentMemory(UploadedFile $upload): array
    {
        if (! function_exists('proc_open') || ! is_readable('/proc/self/status')) {
            return [
                'processor_peak_rss_additional_bytes' => null,
                'processor_elapsed_ms' => 0.0,
            ];
        }

        $script = <<<'PHP'
require $argv[1];
$app = require $argv[2];
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$path = $argv[3];
$upload = new Illuminate\Http\UploadedFile($path, basename($path), mime_content_type($path), UPLOAD_ERR_OK, true);
$readRss = static function (string $field): ?int {
    $status = @file_get_contents('/proc/self/status');
    if (! is_string($status) || ! preg_match('/^'.$field.':\\s+(\\d+)\\s+kB$/m', $status, $matches)) {
        return null;
    }

    return (int) $matches[1] * 1024;
};
$baselineRss = $readRss('VmRSS');
memory_reset_peak_usage();
$memoryBefore = memory_get_usage(false);
$startedAt = hrtime(true);
$inspection = app(App\Services\Media\ImageInspector::class)->inspect($upload);
$processed = app(App\Services\Media\NativeGdImageProcessor::class)->process($upload, $inspection);
echo json_encode([
    'output_bytes' => strlen($processed->bytes),
    'output_dimensions' => $processed->width.'x'.$processed->height,
    'php_peak_additional_bytes' => max(0, memory_get_peak_usage(false) - $memoryBefore),
    'rss_additional_bytes' => $baselineRss === null || $readRss('VmHWM') === null
        ? null
        : max(0, $readRss('VmHWM') - $baselineRss),
    'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
], JSON_THROW_ON_ERROR);
PHP;
        $process = proc_open([
            PHP_BINARY,
            '-d',
            'memory_limit=128M',
            '-r',
            $script,
            base_path('vendor/autoload.php'),
            base_path('bootstrap/app.php'),
            (string) $upload->getRealPath(),
        ], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (! is_resource($process)) {
            return [
                'processor_peak_rss_additional_bytes' => null,
                'processor_elapsed_ms' => 0.0,
            ];
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errorOutput = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $measurement = is_string($output) ? json_decode($output, true) : null;

        $this->assertSame(0, $exitCode, 'The isolated image processing benchmark must exit successfully. '.$errorOutput);
        $this->assertIsArray($measurement, 'The isolated image processing benchmark must return JSON output.');

        return [
            'processor_peak_rss_additional_bytes' => $measurement['rss_additional_bytes'] ?? null,
            'processor_elapsed_ms' => (float) ($measurement['elapsed_ms'] ?? 0.0),
        ];
    }

    private function ownerAndCafe(array $cafeAttributes = []): array
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id, ...$cafeAttributes]);

        return [$owner, $cafe];
    }

    private function profileAttributes(): array
    {
        return [
            'name' => 'Cafe Upload Test',
            'area' => 'Batam Center',
            'address' => 'Jalan Kopi No. 1',
        ];
    }

    private function upload(User $owner, string $format, ?UploadedFile $upload = null): void
    {
        $response = $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            ...$this->profileAttributes(),
            'image' => $upload ?? $this->uploadedImage($format, 60, 40),
        ]);
        $response->assertRedirect();
    }

    private function uploadedImage(string $format, int $width, int $height, bool $transparent = false, string $clientMime = ''): UploadedFile
    {
        return $this->uploadedBytes(
            $this->imageBytes($format, $width, $height, $transparent),
            'upload.'.($format === 'jpeg' ? 'jpg' : $format),
            $clientMime !== '' ? $clientMime : match ($format) {
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
            },
        );
    }

    private function imageBytes(string $format, int $width, int $height, bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        if (! $image instanceof \GdImage) {
            throw new RuntimeException('Could not create a disposable image fixture.');
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, $transparent
            ? imagecolorallocatealpha($image, 0, 0, 0, 127)
            : imagecolorallocate($image, 80, 49, 31));

        ob_start();
        $encoded = match ($format) {
            'jpeg' => imagejpeg($image, null, 88),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
            'gif' => imagegif($image),
        };
        $bytes = ob_get_clean();
        imagedestroy($image);

        if (! $encoded || ! is_string($bytes)) {
            throw new RuntimeException('Could not encode a disposable image fixture.');
        }

        return $bytes;
    }

    private function uploadedGif(int $width, int $height): UploadedFile
    {
        return $this->uploadedBytes($this->imageBytes('gif', $width, $height), 'animated.gif', 'image/gif');
    }

    private function uploadedJpegWithOrientation(int $width, int $height, int $orientation): UploadedFile
    {
        $jpeg = $this->imageBytes('jpeg', $width, $height);
        $tiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00".chr($orientation)."\x00\x00\x00\x00\x00\x00\x00";
        $payload = "Exif\x00\x00".$tiff;
        $segment = "\xff\xe1".pack('n', strlen($payload) + 2).$payload;
        $bytes = substr($jpeg, 0, 2).$segment.substr($jpeg, 2);

        return $this->uploadedBytes($bytes, 'orientation.jpg', 'image/jpeg');
    }

    private function injectAnimatedPngChunk(string $png): string
    {
        $endChunk = strrpos($png, "\x00\x00\x00\x00IEND");
        if ($endChunk === false) {
            throw new RuntimeException('PNG fixture has no IEND chunk.');
        }

        $animationControlChunk = pack('N', 8).'acTL'.pack('NN', 1, 0)."\x00\x00\x00\x00";

        return substr($png, 0, $endChunk).$animationControlChunk.substr($png, $endChunk);
    }

    private function injectAnimatedWebpChunk(string $webp): string
    {
        $chunk = 'ANIM'.pack('V', 6).str_repeat("\x00", 6);
        $animated = substr($webp, 0, 12).substr($webp, 12).$chunk;

        return substr($animated, 0, 4).pack('V', strlen($animated) - 8).substr($animated, 8);
    }

    private function uploadedBytes(string $bytes, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cafefinder-media-upload-');
        if ($path === false) {
            throw new RuntimeException('Could not create a disposable upload fixture.');
        }

        $this->temporaryFiles[] = $path;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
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
