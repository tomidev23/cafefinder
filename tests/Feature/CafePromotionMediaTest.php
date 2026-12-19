<?php

namespace Tests\Feature;

use App\Enums\CafePromotionStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Cafe;
use App\Models\CafePromotion;
use App\Models\MediaAsset;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use App\Services\CafePromotionService;
use Database\Seeders\SubscriptionPlanCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CafePromotionMediaTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temporaryFiles = [];

    private string $temporaryStorageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryStorageRoot = sys_get_temp_dir().'/cafefinder-promotion-media-'.(string) Str::ulid();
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

    public function test_valid_raster_uploads_create_private_processed_promotion_assets(): void
    {
        [$owner, $cafe, $promotion] = $this->ownerCafePromotion(['media_path' => 'legacy/promotion.jpg']);

        foreach (['jpeg', 'png', 'webp'] as $format) {
            $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
                route('owner.promotions.media.store', $promotion),
                ['image' => $this->uploadedImage($format, 2400, 1200, $format === 'png')],
            );

            $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.imageUrl', route('owner.promotions.media.show', $promotion, false));

            $promotion->refresh();
            $asset = MediaAsset::query()->findOrFail($promotion->media_asset_id);
            $this->assertSame($cafe->id, $asset->cafe_id);
            $this->assertSame($owner->id, $asset->uploaded_by);
            $this->assertSame(MediaPurpose::PROMOTION, $asset->purpose);
            $this->assertSame(MediaStatus::READY, $asset->status);
            $this->assertSame('image/webp', $asset->mime_type);
            $this->assertSame(1600, $asset->width);
            $this->assertSame(800, $asset->height);
            $this->assertStringStartsWith("cafes/{$cafe->id}/promotions/", $asset->object_key);
            $this->assertStringEndsWith('.webp', $asset->object_key);
            $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
            $this->assertFalse(Storage::disk('public')->exists($asset->object_key));
            $this->assertSame('legacy/promotion.jpg', $promotion->media_path);
            $this->assertSame([], Storage::disk('media-staging')->allFiles());
        }
    }

    public function test_replacement_and_removal_retire_references_without_deleting_historical_objects(): void
    {
        [$owner, $cafe, $promotion] = $this->ownerCafePromotion();
        $this->upload($owner, $promotion, 'jpeg');
        $promotion->refresh();
        $first = MediaAsset::query()->findOrFail($promotion->media_asset_id);

        $this->upload($owner, $promotion, 'png');
        $promotion->refresh();
        $second = MediaAsset::query()->findOrFail($promotion->media_asset_id);
        $first->refresh();

        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertSame(MediaStatus::RETIRED, $first->status);
        $this->assertSame($second->getKey(), $first->replaced_by_id);
        $this->assertNotNull($first->retired_at);
        $this->assertTrue(Storage::disk('media')->exists($first->object_key));
        $this->assertSame(MediaStatus::READY, $second->status);

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
            ->deleteJson(route('owner.promotions.media.destroy', $promotion))
            ->assertOk()->assertJsonPath('data.imageUrl', null);

        $promotion->refresh();
        $second->refresh();
        $this->assertNull($promotion->media_asset_id);
        $this->assertSame(MediaStatus::RETIRED, $second->status);
        $this->assertNotNull($second->retired_at);
        $this->assertTrue(Storage::disk('media')->exists($second->object_key));
        $this->assertDatabaseCount('media_assets', 2);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_promotion_processor_preserves_transparency_and_normalizes_exif_orientation(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $this->upload($owner, $promotion, 'png', $this->uploadedImage('png', 20, 20, transparent: true));
        $transparentAsset = MediaAsset::query()->findOrFail($promotion->fresh()->media_asset_id);
        $decoded = imagecreatefromstring(Storage::disk('media')->get($transparentAsset->object_key));
        $this->assertInstanceOf(\GdImage::class, $decoded);
        $alpha = (imagecolorat($decoded, 0, 0) >> 24) & 0x7F;
        $this->assertGreaterThanOrEqual(120, $alpha);
        imagedestroy($decoded);

        $this->upload($owner, $promotion, 'jpeg', $this->uploadedJpegWithOrientation(40, 20, 6));
        $orientedAsset = MediaAsset::query()->findOrFail($promotion->fresh()->media_asset_id);
        $this->assertSame(20, $orientedAsset->width);
        $this->assertSame(40, $orientedAsset->height);
        $this->assertStringNotContainsString('Exif', Storage::disk('media')->get($orientedAsset->object_key));
    }

    public function test_malformed_exif_and_animated_images_are_rejected(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $jpeg = $this->imageBytes('jpeg', 40, 20);
        $malformedExif = substr($jpeg, 0, 2)."\xff\xe1\x00\x0eExif\x00\x00bad".substr($jpeg, 2);
        $png = $this->injectAnimatedPngChunk($this->imageBytes('png', 24, 16));
        $webp = $this->injectAnimatedWebpChunk($this->imageBytes('webp', 24, 16));

        foreach ([
            $this->uploadedBytes($malformedExif, 'malformed-exif.jpg', 'image/jpeg'),
            $this->uploadedBytes($png, 'animated.png', 'image/png'),
            $this->uploadedBytes($webp, 'animated.webp', 'image/webp'),
        ] as $image) {
            $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
                route('owner.promotions.media.store', $promotion), ['image' => $image],
            )->assertUnprocessable()->assertJsonValidationErrors('image');
        }

        $this->assertNull($promotion->fresh()->media_asset_id);
        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_truncated_exif_ifd_without_next_directory_pointer_is_rejected(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $jpeg = $this->imageBytes('jpeg', 40, 20);
        $orientationEntry = pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 6).pack('v', 0);
        $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', 1).$orientationEntry;
        $payload = "Exif\x00\x00".$tiff;
        $segment = "\xff\xe1".pack('n', strlen($payload) + 2).$payload;
        $malformed = substr($jpeg, 0, 2).$segment.substr($jpeg, 2);

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion),
            ['image' => $this->uploadedBytes($malformed, 'truncated-exif.jpg', 'image/jpeg')],
        )->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->assertNull($promotion->fresh()->media_asset_id);
        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_owner_preview_is_private_and_owner_dto_does_not_expose_storage_details(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $this->upload($owner, $promotion, 'jpeg');
        $promotion->refresh();
        $asset = MediaAsset::query()->findOrFail($promotion->media_asset_id);

        $this->actingAs($owner)->get(route('owner.promotions.media.show', $promotion))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $response = $this->actingAs($owner)->getJson(route('owner.promotions.index'));
        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.data.0.imageUrl', route('owner.promotions.media.show', $promotion, false))
            ->assertJsonPath('data.data.0.imageWidth', $asset->width)
            ->assertJsonPath('data.data.0.imageHeight', $asset->height);
        $this->assertStringNotContainsString($asset->object_key, $response->getContent());
        $this->assertStringNotContainsString($this->temporaryStorageRoot, $response->getContent());

        $visitor = User::factory()->create(['role' => 'visitor']);
        $this->actingAs($visitor)->get(route('owner.promotions.media.show', $promotion))->assertForbidden();
        auth()->logout();
        $this->get(route('owner.promotions.media.show', $promotion))->assertUnauthorized();
    }

    public function test_guests_cross_tenant_owners_and_unprivileged_roles_cannot_manage_promotion_media(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        [, $otherCafe] = $this->ownerCafePromotion();
        $this->get(route('owner.promotions.media.show', $promotion))->assertRedirect();

        $otherOwner = $otherCafe->owner;
        $this->actingAs($otherOwner)->post(route('owner.promotions.media.store', $promotion), [
            'image' => $this->uploadedImage('jpeg', 30, 20),
        ])->assertForbidden();

        $visitor = User::factory()->create(['role' => 'visitor', 'email_verified_at' => now()]);
        $this->actingAs($visitor)->post(route('owner.promotions.media.store', $promotion), [
            'image' => $this->uploadedImage('jpeg', 30, 20),
        ])->assertForbidden();

        $cashier = User::factory()->create(['role' => 'cashier', 'email_verified_at' => now()]);
        $this->actingAs($cashier)->post(route('owner.promotions.media.store', $promotion), [
            'image' => $this->uploadedImage('jpeg', 30, 20),
        ])->assertRedirect();

        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $this->actingAs($admin)->post(route('owner.promotions.media.store', $promotion), [
            'image' => $this->uploadedImage('jpeg', 30, 20),
        ])->assertRedirect();

        $unverifiedOwner = User::factory()->unverified()->create(['role' => 'owner']);
        $unverifiedCafe = Cafe::factory()->for($unverifiedOwner, 'owner')->create();
        $unverifiedPromotion = CafePromotion::factory()->create([
            'cafe_id' => $unverifiedCafe->id,
            'created_by' => $unverifiedOwner->id,
        ]);
        $this->actingAs($unverifiedOwner)->post(route('owner.promotions.media.store', $unverifiedPromotion), [
            'image' => $this->uploadedImage('jpeg', 30, 20),
        ])->assertRedirect();

        $owner->forceFill(['deactivated_at' => now()])->save();
        $this->actingAs($owner)->post(route('owner.promotions.media.store', $promotion), [
            'image' => $this->uploadedImage('jpeg', 30, 20),
        ])->assertRedirect();

        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_upload_rejects_manipulated_registry_fields_and_invalid_images(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion),
            [
                'image' => $this->uploadedImage('jpeg', 40, 30),
                'purpose' => 'cafe_profile',
                'object_key' => '../outside.webp',
                'disk' => 'public',
                'cafe_id' => 999999,
                'media_asset_id' => (string) Str::ulid(),
                'media_path' => '../outside.webp',
            ],
        )->assertUnprocessable()->assertJsonValidationErrors([
            'purpose', 'object_key', 'disk', 'cafe_id', 'media_asset_id', 'media_path',
        ]);

        $this->assertDatabaseCount('media_assets', 0);
    }

    public function test_upload_rejects_unsupported_malformed_oversized_and_excessive_pixel_images(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $invalidImages = [
            $this->uploadedBytes('<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'image.svg', 'image/svg+xml'),
            $this->uploadedBytes("\xff\xd8not-an-image", 'malformed.jpg', 'image/jpeg'),
            $this->uploadedImage('jpeg', 4097, 1),
            $this->uploadedImage('jpeg', 2001, 2000),
            $this->uploadedBytes(str_repeat('x', (2 * 1024 * 1024) + 1), 'large.png', 'image/png'),
        ];

        foreach ($invalidImages as $image) {
            $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
                route('owner.promotions.media.store', $promotion), ['image' => $image],
            )->assertUnprocessable()->assertJsonValidationErrors('image');
        }

        $this->assertNull($promotion->fresh()->media_asset_id);
        $this->assertDatabaseCount('media_assets', 0);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_current_profile_media_cannot_be_reused_as_promotion_media(): void
    {
        [$owner, $cafe, $promotion] = $this->ownerCafePromotion();
        $profileAsset = MediaAsset::query()->create([
            'cafe_id' => $cafe->id,
            'uploaded_by' => $owner->id,
            'purpose' => MediaPurpose::CAFE_PROFILE,
            'disk' => 'media',
            'object_key' => "cafes/{$cafe->id}/profile/".(string) Str::ulid().'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 12,
            'width' => 2,
            'height' => 2,
            'status' => MediaStatus::READY,
        ]);
        DB::table('cafes')->where('id', $cafe->id)->update(['profile_media_id' => $profileAsset->id]);
        DB::table('cafe_promotions')->where('id', $promotion->id)->update(['media_asset_id' => $profileAsset->id]);

        $this->actingAs($owner)->get(route('owner.promotions.media.show', $promotion))->assertNotFound();
        $this->actingAs($owner)->getJson(route('owner.promotions.index'))
            ->assertOk()->assertJsonPath('data.data.0.imageUrl', null);
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion), ['image' => $this->uploadedImage('jpeg', 30, 20)],
        )->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id, 'media_asset_id' => $profileAsset->id]);
    }

    public function test_composite_tenant_constraint_rejects_a_cross_cafe_promotion_media_pointer(): void
    {
        [$firstOwner, , $promotion] = $this->ownerCafePromotion();
        [$secondOwner, $secondCafe] = $this->ownerCafePromotion();
        $otherCafeAsset = MediaAsset::query()->create([
            'cafe_id' => $secondCafe->id,
            'uploaded_by' => $secondOwner->id,
            'purpose' => MediaPurpose::PROMOTION,
            'disk' => 'media',
            'object_key' => "cafes/{$secondCafe->id}/promotions/".(string) Str::ulid().'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 12,
            'width' => 2,
            'height' => 2,
            'status' => MediaStatus::READY,
        ]);

        try {
            DB::table('cafe_promotions')->where('id', $promotion->id)->update(['media_asset_id' => $otherCafeAsset->id]);
            $this->fail('The promotion composite foreign key must reject another cafe media reference.');
        } catch (QueryException) {
            $this->assertNull($promotion->fresh()->media_asset_id);
            $this->assertModelExists($firstOwner);
        }
    }

    public function test_only_drafts_can_change_media_and_media_does_not_change_promotion_state_or_slot_data(): void
    {
        [$owner, $cafe, $promotion] = $this->ownerCafePromotion();
        $service = app(CafePromotionService::class);
        $slotsBefore = $service->ownerIndex($cafe)['slots'];
        $this->upload($owner, $promotion, 'jpeg');

        $promotion->refresh();
        $this->assertSame(CafePromotionStatus::DRAFT, $promotion->status);
        $this->assertNull($promotion->starts_at);
        $this->assertNull($promotion->ends_at);
        $this->assertNull($promotion->activated_at);
        $this->assertSame($slotsBefore, $service->ownerIndex($cafe)['slots']);
        $this->assertSame([], $service->publicPlacements());

        $promotion->forceFill(['status' => CafePromotionStatus::ACTIVE])->save();
        $activeAssetId = $promotion->media_asset_id;
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion), ['image' => $this->uploadedImage('png', 30, 20)],
        )->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->deleteJson(route('owner.promotions.media.destroy', $promotion))->assertUnprocessable();
        $this->assertSame(CafePromotionStatus::ACTIVE, $promotion->fresh()->status);
        $this->assertSame($activeAssetId, $promotion->fresh()->media_asset_id);
    }

    public function test_eligible_public_placement_delivers_image_and_text_only_promotions_remain_supported(): void
    {
        $this->seed(SubscriptionPlanCatalogSeeder::class);
        config([
            'subscriptions.entitlements_enabled' => true,
            'subscriptions.features.promotional_slots' => true,
        ]);
        [$owner, $cafe, $promotion] = $this->ownerCafePromotion([
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addDay(),
        ]);
        $cafe->forceFill(['is_open' => true])->save();
        $growth = SubscriptionPlan::query()->where('slug', 'growth')->firstOrFail();
        $monthlyPrice = SubscriptionPlanPrice::query()
            ->where('subscription_plan_id', $growth->id)
            ->where('billing_interval', 'monthly')
            ->firstOrFail();
        Subscription::factory()->for($cafe)->for($monthlyPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $this->upload($owner, $promotion, 'jpeg', $this->uploadedImage('jpeg', 1200, 600));
        $this->assertSame(CafePromotionStatus::DRAFT, $promotion->fresh()->status);

        app(CafePromotionService::class)->activate($promotion->fresh(), $owner);
        $placements = app(CafePromotionService::class)->publicPlacements();
        $this->assertCount(1, $placements);
        $this->assertSame($promotion->id, $placements[0]['id']);
        $this->assertSame($promotion->title, $placements[0]['media']['alt']);
        $this->assertSame(1200, $placements[0]['media']['width']);
        $this->assertStringContainsString('thumbnail', $placements[0]['media']['srcSet']);

        auth()->logout();
        $imageResponse = $this->get($placements[0]['media']['src'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, public');
        $promotionEtag = $imageResponse->headers->get('ETag');
        $this->assertIsString($promotionEtag);
        $this->withHeaders(['If-None-Match' => $promotionEtag])
            ->get($placements[0]['media']['src'])
            ->assertStatus(304);

        [$textOwner, $textCafe, $textOnly] = $this->ownerCafePromotion([
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addDay(),
        ]);
        $textCafe->forceFill(['is_open' => true])->save();
        Subscription::factory()->for($textCafe)->for($monthlyPrice, 'price')->create([
            'status' => SubscriptionStatus::ACTIVE,
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        app(CafePromotionService::class)->activate($textOnly, $textOwner);
        $textPlacements = app(CafePromotionService::class)->publicPlacements();
        $textPlacement = collect($textPlacements)->firstWhere('id', $textOnly->id);
        $this->assertIsArray($textPlacement);
        $this->assertNull($textPlacement['media']);

        app(CafePromotionService::class)->pause($promotion->fresh(), $owner);
        $this->withHeaders(['If-None-Match' => $promotionEtag])
            ->get($placements[0]['media']['src'])
            ->assertNotFound();
    }

    public function test_failed_storage_write_preserves_the_current_image_reference(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $this->upload($owner, $promotion, 'jpeg');
        $previousMediaId = $promotion->fresh()->media_asset_id;
        $blockedRoot = $this->temporaryStorageRoot.'/not-a-directory';
        file_put_contents($blockedRoot, 'disposable');
        config(['filesystems.disks.media.root' => $blockedRoot]);
        Storage::forgetDisk('media');

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion), ['image' => $this->uploadedImage('png', 30, 20)],
        )->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->assertSame($previousMediaId, $promotion->fresh()->media_asset_id);
        $this->assertDatabaseCount('media_assets', 1);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_failed_database_write_preserves_current_image_and_compensates_unreferenced_object(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();
        $this->upload($owner, $promotion, 'jpeg');
        $previousMediaId = $promotion->fresh()->media_asset_id;
        Event::listen('eloquent.creating: '.MediaAsset::class, function (): never {
            throw new RuntimeException('Disposable simulated registry failure.');
        });

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion), ['image' => $this->uploadedImage('png', 30, 20)],
        )->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->assertSame($previousMediaId, $promotion->fresh()->media_asset_id);
        $this->assertDatabaseCount('media_assets', 1);
        $files = Storage::disk('media')->allFiles();
        $this->assertCount(1, $files);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_upload_rate_limit_is_bounded_per_owner_and_ip(): void
    {
        [$owner, , $promotion] = $this->ownerCafePromotion();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->actingAs($owner)->post(route('owner.promotions.media.store', $promotion), [
                'image' => $this->uploadedImage('jpeg', 24, 16),
            ])->assertOk();
        }

        $this->actingAs($owner)->post(route('owner.promotions.media.store', $promotion), [
            'image' => $this->uploadedImage('jpeg', 24, 16),
        ])->assertTooManyRequests();
    }

    public function test_migration_refuses_rollback_when_promotion_media_history_exists(): void
    {
        [$owner, $cafe, $promotion] = $this->ownerCafePromotion();
        $asset = MediaAsset::query()->create([
            'cafe_id' => $cafe->id,
            'uploaded_by' => $owner->id,
            'purpose' => MediaPurpose::PROMOTION,
            'disk' => 'media',
            'object_key' => "cafes/{$cafe->id}/promotions/".(string) Str::ulid().'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 12,
            'width' => 2,
            'height' => 2,
            'status' => MediaStatus::READY,
        ]);
        $promotion->forceFill(['media_asset_id' => $asset->id])->save();
        $migration = require database_path('migrations/2026_12_17_085952_add_media_asset_id_to_cafe_promotions_table.php');

        try {
            $migration->down();
            $this->fail('Promotion media history must survive migration rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Promotion media references exist', $exception->getMessage());
            $this->assertDatabaseHas('cafe_promotions', ['id' => $promotion->id, 'media_asset_id' => $asset->id]);
        }
    }

    public function test_empty_promotion_media_migration_can_roll_back_and_reapply_without_losing_legacy_data(): void
    {
        $legacyPromotion = CafePromotion::factory()->create(['media_path' => 'legacy/promotion.webp']);
        $migration = require database_path('migrations/2026_12_17_085952_add_media_asset_id_to_cafe_promotions_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('cafe_promotions', 'media_asset_id'));
        $migration->up();

        $this->assertTrue(Schema::hasColumn('cafe_promotions', 'media_asset_id'));
        $this->assertDatabaseHas('cafe_promotions', ['id' => $legacyPromotion->id, 'media_path' => 'legacy/promotion.webp']);
    }

    /** @return array{User, Cafe, CafePromotion} */
    private function ownerCafePromotion(array $promotionAttributes = []): array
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
            ...$promotionAttributes,
        ]);

        return [$owner, $cafe, $promotion];
    }

    private function upload(User $owner, CafePromotion $promotion, string $format, ?UploadedFile $image = null): void
    {
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.promotions.media.store', $promotion),
            ['image' => $image ?? $this->uploadedImage($format, 80, 60)],
        )->assertOk();
    }

    private function uploadedImage(string $format, int $width, int $height, bool $transparent = false): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        if (! $image instanceof \GdImage) {
            throw new RuntimeException('Could not create a disposable image fixture.');
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, $transparent
            ? imagecolorallocatealpha($image, 0, 0, 0, 127)
            : imagecolorallocate($image, 86, 49, 31));
        ob_start();
        $encoded = match ($format) {
            'jpeg' => imagejpeg($image, null, 88),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
        };
        $bytes = ob_get_clean();
        imagedestroy($image);
        if (! $encoded || ! is_string($bytes)) {
            throw new RuntimeException('Could not encode a disposable image fixture.');
        }

        return $this->uploadedBytes($bytes, 'upload.'.($format === 'jpeg' ? 'jpg' : $format), match ($format) {
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        });
    }

    private function uploadedBytes(string $bytes, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cafefinder-promotion-media-upload-');
        if ($path === false) {
            throw new RuntimeException('Could not create a disposable upload fixture.');
        }

        $this->temporaryFiles[] = $path;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function imageBytes(string $format, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        if (! $image instanceof \GdImage) {
            throw new RuntimeException('Could not create a disposable image fixture.');
        }

        imagefill($image, 0, 0, imagecolorallocate($image, 86, 49, 31));
        ob_start();
        $encoded = match ($format) {
            'jpeg' => imagejpeg($image, null, 88),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
        };
        $bytes = ob_get_clean();
        imagedestroy($image);
        if (! $encoded || ! is_string($bytes)) {
            throw new RuntimeException('Could not encode a disposable image fixture.');
        }

        return $bytes;
    }

    private function uploadedJpegWithOrientation(int $width, int $height, int $orientation): UploadedFile
    {
        $jpeg = $this->imageBytes('jpeg', $width, $height);
        $tiff = "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00".chr($orientation)."\x00\x00\x00\x00\x00\x00\x00";
        $payload = "Exif\x00\x00".$tiff;
        $segment = "\xff\xe1".pack('n', strlen($payload) + 2).$payload;

        return $this->uploadedBytes(substr($jpeg, 0, 2).$segment.substr($jpeg, 2), 'orientation.jpg', 'image/jpeg');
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
