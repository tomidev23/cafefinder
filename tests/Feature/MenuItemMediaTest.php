<?php

namespace Tests\Feature;

use App\Enums\CafeVerificationStatus;
use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Cafe\OwnerDashboardPageData;
use App\Services\Cafe\PosTerminalPageData;
use App\Services\Cafe\PublicCafePageData;
use App\Services\CafePageData;
use App\Services\Media\CafeProfileMediaService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MenuItemMediaTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryStorageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryStorageRoot = sys_get_temp_dir().'/cafefinder-menu-media-'.(string) Str::ulid();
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
        $this->deleteDirectory($this->temporaryStorageRoot);

        parent::tearDown();
    }

    public function test_owner_can_create_and_manage_processed_menu_images_without_changing_menu_financial_or_availability_fields(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.menu.store'),
            [
                'name' => 'Kopi Gula Aren',
                'category' => 'Kopi Susu',
                'price' => 28000,
                'description' => 'Espresso dan gula aren.',
                'serving_temperature' => 'ice',
                'barista_recommendation' => true,
                'in_stock' => true,
                'image' => $this->uploadedImage('jpeg', 1600, 800),
            ],
        );

        $response->assertRedirect()->assertSessionHasNoErrors();
        $menuItem = DB::table('menu_items')->where('cafe_id', $cafe->id)->first();
        $this->assertNotNull($menuItem);
        $asset = MediaAsset::query()->findOrFail($menuItem->image_media_id);
        $this->assertSame(MediaPurpose::MENU_ITEM, $asset->purpose);
        $this->assertSame(MediaStatus::READY, $asset->status);
        $this->assertSame($owner->id, $asset->uploaded_by);
        $this->assertSame($cafe->id, $asset->cafe_id);
        $this->assertSame('image/webp', $asset->mime_type);
        $this->assertSame(800, $asset->width);
        $this->assertSame(400, $asset->height);
        $this->assertStringStartsWith("cafes/{$cafe->id}/menus/", $asset->object_key);
        $this->assertStringEndsWith('.webp', $asset->object_key);
        $this->assertSame('/images/cafe-placeholder.svg', $menuItem->image);
        $this->assertTrue(Storage::disk('media')->exists($asset->object_key));
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
        $this->assertEquals(28000, (float) $menuItem->price);
        $this->assertSame(1, (int) $menuItem->in_stock);
        $this->assertSame(1, (int) $menuItem->barista_recommendation);

        $upload = $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)->post(
            route('owner.menu.media.store', ['id' => $menuItem->id]),
            ['image' => $this->uploadedImage('png', 100, 60, transparent: true)],
        );
        $upload->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.imageWidth', 100)
            ->assertJsonPath('data.imageHeight', 60);
        $first = $asset->fresh();
        $menuItem = DB::table('menu_items')->find($menuItem->id);
        $second = MediaAsset::query()->findOrFail($menuItem->image_media_id);
        $processedImage = imagecreatefromstring(Storage::disk('media')->get($second->object_key));
        $this->assertInstanceOf(\GdImage::class, $processedImage);
        $alpha = (imagecolorat($processedImage, 0, 0) >> 24) & 0x7F;
        imagedestroy($processedImage);
        $this->assertGreaterThanOrEqual(120, $alpha, 'Transparent menu art remains transparent after WebP processing.');
        $this->assertSame(MediaStatus::RETIRED, $first->status);
        $this->assertSame($second->getKey(), $first->replaced_by_id);
        $this->assertTrue(Storage::disk('media')->exists($first->object_key));
        $this->assertEquals(28000, (float) $menuItem->price);
        $this->assertSame(1, (int) $menuItem->in_stock);

        $imageUrl = route('media.menu-item.show', [
            'menuItem' => $menuItem->id,
            'mediaAsset' => $second->getKey(),
        ], absolute: false);
        $this->actingAs($owner)->get($imageUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($owner)->deleteJson(route('owner.menu.media.destroy', ['id' => $menuItem->id]))
            ->assertOk()
            ->assertJsonPath('data.imageUrl', null);
        $menuItem = DB::table('menu_items')->find($menuItem->id);
        $second->refresh();
        $this->assertNull($menuItem->image_media_id);
        $this->assertSame('/images/cafe-placeholder.svg', $menuItem->image);
        $this->assertSame(MediaStatus::RETIRED, $second->status);
        $this->assertTrue(Storage::disk('media')->exists($second->object_key));
        $this->assertDatabaseCount('media_assets', 2);
    }

    public function test_menu_image_projection_is_batched_for_owner_pos_and_on_demand_visitor_catalog(): void
    {
        [$owner, $cafe] = $this->ownerAndCafe();
        $menuItemId = $this->menuItem($cafe, ['in_stock' => true]);
        $this->upload($owner, $menuItemId, 'png', 400, 240);
        $secondMenuItemId = $this->menuItem($cafe, ['name' => 'Second image', 'in_stock' => true]);
        $this->upload($owner, $secondMenuItemId, 'jpeg', 400, 240);
        app(CafeProfileMediaService::class)->replace(
            $cafe,
            $owner,
            $this->uploadedImage('jpeg', 1200, 800),
        );
        $menuItem = DB::table('menu_items')->find($menuItemId);
        $asset = MediaAsset::query()->findOrFail($menuItem->image_media_id);
        $expectedUrl = route('media.menu-item.show', [
            'menuItem' => $menuItemId,
            'mediaAsset' => $asset->getKey(),
        ], absolute: false);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $ownerData = app(OwnerDashboardPageData::class)->owner($owner);
        $ownerQueries = DB::getQueryLog();
        $ownerMediaQueries = collect($ownerQueries)->filter(fn (array $query): bool => str_contains($query['query'], 'media_assets'))->count();
        DB::disableQueryLog();
        $this->assertSame(3, $ownerMediaQueries, 'Owner media uses one profile asset projection, one menu asset join, and one bounded menu variant query regardless of item count.');
        $ownerItem = collect($ownerData['menuItems'])->firstWhere('id', $menuItemId);
        $this->assertSame($expectedUrl, $ownerItem['image']);
        $this->assertStringContainsString('thumbnail', $ownerItem['image_srcset']);
        $this->assertTrue($ownerItem['image_managed']);
        $this->assertArrayNotHasKey('image_media_id', $ownerItem);
        $this->assertArrayNotHasKey('object_key', $ownerItem);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $posData = app(PosTerminalPageData::class)->pos($owner);
        $posQueries = DB::getQueryLog();
        $posMediaQueries = collect($posQueries)->filter(fn (array $query): bool => str_contains($query['query'], 'media_assets'))->count();
        DB::disableQueryLog();
        $this->assertSame(2, $posMediaQueries, 'POS menu media should use one asset query and one bounded variant query regardless of item count.');
        $posItem = collect($posData['posProducts'])->firstWhere('id', $menuItemId);
        $this->assertSame($expectedUrl, $posItem['image']);
        $this->assertStringContainsString('thumbnail', $posItem['imageSrcSet']);
        $this->assertArrayNotHasKey('object_key', $posItem);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $visitorCatalog = app(PublicCafePageData::class)->orderCatalog($cafe);
        $visitorQueries = DB::getQueryLog();
        $visitorMediaQueries = collect($visitorQueries)->filter(fn (array $query): bool => str_contains($query['query'], 'media_assets'))->count();
        DB::disableQueryLog();
        $this->assertSame(2, $visitorMediaQueries, 'On-demand visitor menu media should use one asset query and one bounded variant query regardless of item count.');
        $visitorItem = collect($visitorCatalog['menuItems'])->firstWhere('id', (string) $menuItemId);
        $this->assertSame($expectedUrl, $visitorItem['image']);
        $this->assertStringContainsString('thumbnail', $visitorItem['imageSrcSet']);
        $this->assertArrayNotHasKey('object_key', $visitorItem);

        $stripResponsiveFields = static function (mixed $value) use (&$stripResponsiveFields): mixed {
            if (! is_array($value)) {
                return $value;
            }

            foreach (['image_srcset', 'imageSrcSet', 'image_width', 'imageWidth', 'image_height', 'imageHeight', 'srcSet'] as $key) {
                unset($value[$key]);
            }

            foreach ($value as $key => $nested) {
                $value[$key] = $stripResponsiveFields($nested);
            }

            return $value;
        };
        $payloadSize = static fn (mixed $data): int => strlen((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        auth()->logout();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $homeResponse = $this->get('/')->assertOk();
        $homeQueries = DB::getQueryLog();
        DB::disableQueryLog();
        preg_match('/data-page="([^"]*)"/', $homeResponse->getContent(), $pageMatch);
        $homePage = isset($pageMatch[1]) ? json_decode(html_entity_decode($pageMatch[1], ENT_QUOTES | ENT_HTML5), true) : null;
        $this->assertIsArray($homePage);
        $homeData = $homePage['props']['homeData'] ?? null;
        $this->assertIsArray($homeData);

        $visitor = User::factory()->create(['role' => 'visitor']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $visitorData = app(CafePageData::class)->visitor($visitor);
        $visitorInitialQueries = DB::getQueryLog();
        DB::disableQueryLog();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $searchResponse = $this->actingAs($visitor)->getJson(route('api.v2.cafes.index', [
            'q' => $cafe->name,
            'per_page' => 20,
        ]))->assertOk();
        $searchQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $searchPayload = $searchResponse->json();
        $this->assertCount(1, $searchPayload['data']);
        $searchCafe = $searchPayload['data'][0];
        $this->assertSame(1200, $searchCafe['image_width']);
        $this->assertStringContainsString('thumbnail', $searchCafe['image_srcset']);
        $this->assertSame(2, collect($searchQueries)->filter(
            fn (array $query): bool => str_contains($query['query'], 'media_assets') || str_contains($query['query'], 'media_asset_variants'),
        )->count(), 'Search media metadata must load in two bounded eager queries for the selected page, not one query per cafe.');

        fwrite(STDOUT, 'MEDIA_DELIVERY_PROJECTION_BENCHMARK '.json_encode([
            'fixture_menu_items' => 2,
            'owner_total_queries' => count($ownerQueries),
            'owner_asset_and_variant_queries' => $ownerMediaQueries,
            'owner_current_payload_bytes' => $payloadSize($ownerData['menuItems']),
            'owner_primary_only_payload_bytes' => $payloadSize($stripResponsiveFields($ownerData['menuItems'])),
            'pos_total_queries' => count($posQueries),
            'pos_asset_and_variant_queries' => $posMediaQueries,
            'pos_current_payload_bytes' => $payloadSize($posData['posProducts']),
            'pos_primary_only_payload_bytes' => $payloadSize($stripResponsiveFields($posData['posProducts'])),
            'visitor_total_queries' => count($visitorQueries),
            'visitor_asset_and_variant_queries' => $visitorMediaQueries,
            'visitor_current_payload_bytes' => $payloadSize($visitorCatalog['menuItems']),
            'visitor_primary_only_payload_bytes' => $payloadSize($stripResponsiveFields($visitorCatalog['menuItems'])),
            'homepage_total_queries' => count($homeQueries),
            'homepage_media_queries' => collect($homeQueries)->filter(fn (array $query): bool => str_contains($query['query'], 'media_assets') || str_contains($query['query'], 'media_asset_variants'))->count(),
            'homepage_props_bytes' => $payloadSize($homeData),
            'homepage_primary_only_props_bytes' => $payloadSize($stripResponsiveFields($homeData)),
            'visitor_initial_total_queries' => count($visitorInitialQueries),
            'visitor_initial_media_queries' => collect($visitorInitialQueries)->filter(fn (array $query): bool => str_contains($query['query'], 'media_assets') || str_contains($query['query'], 'media_asset_variants'))->count(),
            'visitor_initial_props_bytes' => $payloadSize($visitorData),
            'visitor_initial_primary_only_props_bytes' => $payloadSize($stripResponsiveFields($visitorData)),
            'visitor_search_total_queries' => count($searchQueries),
            'visitor_search_media_queries' => collect($searchQueries)->filter(fn (array $query): bool => str_contains($query['query'], 'media_assets') || str_contains($query['query'], 'media_asset_variants'))->count(),
            'visitor_search_http_bytes' => strlen($searchResponse->getContent()),
            'visitor_search_primary_only_bytes' => $payloadSize($stripResponsiveFields($searchPayload)),
            'method' => 'One representative cafe with a 1200x800 managed profile image and two managed menu images. Owner media query count includes one profile asset projection, one menu asset join, and one bounded menu variant query. Other counts measure actual request/service query logs. Payload values are UTF-8 JSON byte lengths; API search is actual HTTP JSON, home is serialized Inertia homeData props, initial visitor is service props. Primary-only comparator strips only responsive srcset/dimension metadata; primary media URLs remain. It is a reconstructed same-fixture comparison, not a separately executed historical build.',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);

        $this->actingAs($visitor)->getJson(route('visitor.cafes.order-catalog', ['cafe' => $cafe->id]))
            ->assertOk()
            ->assertJsonPath('menuItems.0.image', $expectedUrl)
            ->assertJsonMissingPath('menuItems.0.object_key');
        $this->actingAs($visitor)->get($expectedUrl)->assertOk();
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'cafe_id' => $cafe->id,
            'cashier_pin' => Hash::make('738291'),
            'pos_permissions' => ['transactions'],
        ]);
        $this->actingAsWithCashierSession($cashier)->get($expectedUrl)->assertOk();
        $otherOwner = User::factory()->create(['role' => 'owner']);
        $otherCafe = Cafe::factory()->for($otherOwner, 'owner')->create();
        $otherCafeCashier = User::factory()->create([
            'role' => 'cashier',
            'cafe_id' => $otherCafe->id,
            'cashier_pin' => Hash::make('738292'),
            'pos_permissions' => ['transactions'],
        ]);
        $cafe->forceFill(['suspended_at' => now()])->save();
        $this->actingAsWithCashierSession($otherCafeCashier)->get($expectedUrl)->assertNotFound();
        $cafe->forceFill(['suspended_at' => null])->save();
        $owner->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($visitor)->get($expectedUrl)->assertOk();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $cafe->forceFill(['suspended_at' => now()])->save();
        $this->actingAs($visitor)->get($expectedUrl)->assertNotFound();
        $this->actingAs($owner)->get($expectedUrl)->assertOk();
        $cafe->forceFill(['suspended_at' => null, 'archived_at' => now()])->save();
        $this->actingAs($visitor)->get($expectedUrl)->assertNotFound();
    }

    public function test_public_variants_revalidate_visibility_before_returning_not_modified(): void
    {
        [$owner, $cafe, $menuItemId] = $this->ownerCafeMenu(['in_stock' => true]);
        $this->upload($owner, $menuItemId, 'jpeg', 800, 400);
        $menuItem = DB::table('menu_items')->find($menuItemId);
        $asset = MediaAsset::query()->findOrFail($menuItem->image_media_id);
        $variant = DB::table('media_asset_variants')
            ->where('media_asset_id', $asset->getKey())
            ->where('variant_type', 'thumbnail')
            ->first();
        $this->assertNotNull($variant);
        $this->assertSame(320, (int) $variant->width);
        $this->assertSame(160, (int) $variant->height);

        $variantUrl = route('media.menu-item.show', [
            'menuItem' => $menuItemId,
            'mediaAsset' => $asset->getKey(),
            'variant' => 'thumbnail',
        ], absolute: false);
        auth()->logout();
        $response = $this->get($variantUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, public')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $etag = $response->headers->get('ETag');
        $this->assertIsString($etag);

        $this->withHeaders(['If-None-Match' => $etag])->get($variantUrl)->assertStatus(304);

        $cafe->forceFill(['suspended_at' => now()])->save();
        $this->withHeaders(['If-None-Match' => $etag])->get($variantUrl)->assertNotFound();
        $cafe->forceFill(['suspended_at' => null])->save();

        $this->upload($owner, $menuItemId, 'png', 800, 400);
        $this->withHeaders(['If-None-Match' => $etag])->get($variantUrl)->assertNotFound();
        $this->assertTrue(Storage::disk('media')->exists($variant->object_key));
        $this->assertDatabaseHas('media_asset_variants', [
            'id' => $variant->id,
            'status' => MediaStatus::RETIRED->value,
        ]);
    }

    public function test_menu_image_mutations_are_owner_scoped_and_media_purpose_is_verified(): void
    {
        [$owner, $cafe, $menuItemId] = $this->ownerCafeMenu();
        [, $otherCafe, $otherMenuItemId] = $this->ownerCafeMenu();
        $this->upload($owner, $menuItemId, 'jpeg');
        $menuItem = DB::table('menu_items')->find($menuItemId);
        $asset = MediaAsset::query()->findOrFail($menuItem->image_media_id);

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
            ->post(route('owner.menu.media.store', ['id' => $otherMenuItemId]), ['image' => $this->uploadedImage('png', 32, 24)])
            ->assertNotFound();
        $this->assertSame($asset->getKey(), DB::table('menu_items')->find($menuItemId)->image_media_id);

        $visitor = User::factory()->create(['role' => 'visitor']);
        $cashier = User::factory()->create(['role' => 'cashier', 'cafe_id' => $cafe->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        foreach ([$visitor, $cashier] as $unauthorizedUser) {
            $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($unauthorizedUser)
                ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 32, 24)]);
            $this->assertContains($response->status(), [401, 403]);
        }
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($admin)
            ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 32, 24)])
            ->assertRedirect();
        $this->assertSame($asset->getKey(), DB::table('menu_items')->find($menuItemId)->image_media_id);

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
            ->post(route('owner.menu.store'), [
                'name' => 'Injected menu image',
                'category' => 'Minuman',
                'price' => 12000,
                'cafe_id' => $otherCafe->id,
                'image_media_id' => $asset->getKey(),
                'purpose' => MediaPurpose::MENU_ITEM->value,
                'disk' => 'media',
                'object_key' => $asset->object_key,
            ])
            ->assertJsonValidationErrors(['cafe_id', 'image_media_id', 'purpose', 'disk', 'object_key']);
        $this->assertSame(1, DB::table('menu_items')->where('cafe_id', $cafe->id)->count());

        $unverifiedOwner = User::factory()->unverified()->create(['role' => 'owner']);
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($unverifiedOwner)
            ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 32, 24)])
            ->assertForbidden();
        $deactivatedOwner = User::factory()->create(['role' => 'owner', 'deactivated_at' => now()]);
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($deactivatedOwner)
            ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 32, 24)])
            ->assertUnauthorized();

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
        $otherAsset = MediaAsset::query()->create([
            'cafe_id' => $otherCafe->id,
            'uploaded_by' => null,
            'purpose' => MediaPurpose::MENU_ITEM,
            'disk' => 'media',
            'object_key' => "cafes/{$otherCafe->id}/menus/".(string) Str::ulid().'.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 12,
            'width' => 2,
            'height' => 2,
            'status' => MediaStatus::READY,
        ]);

        try {
            DB::table('menu_items')->where('id', $menuItemId)->update(['image_media_id' => $otherAsset->getKey()]);
            $this->fail('A menu item must not reference a media asset owned by a different cafe.');
        } catch (QueryException) {
            $this->assertSame($asset->getKey(), DB::table('menu_items')->find($menuItemId)->image_media_id);
        }

        DB::table('menu_items')->where('id', $menuItemId)->update(['image_media_id' => $profileAsset->getKey()]);
        $profileUrl = route('media.menu-item.show', ['menuItem' => $menuItemId, 'mediaAsset' => $profileAsset->getKey()], absolute: false);
        $this->actingAs($visitor)->get($profileUrl)->assertNotFound();
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
            ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 32, 24)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        DB::table('menu_items')->where('id', $menuItemId)->update(['image_media_id' => $asset->getKey()]);
        $otherMenuItemUrl = route('media.menu-item.show', ['menuItem' => $menuItemId, 'mediaAsset' => $otherAsset->getKey()], absolute: false);
        $this->actingAs($visitor)->get($otherMenuItemUrl)->assertNotFound();
    }

    public function test_invalid_animated_oversized_and_malformed_menu_images_are_rejected(): void
    {
        [$owner, , $menuItemId] = $this->ownerCafeMenu();
        $oversized = $this->uploadedBytes($this->imageBytes('jpeg', 16, 16).str_repeat('x', 2 * 1024 * 1024), 'large.jpg', 'image/jpeg');
        $tooManyPixels = $this->uploadedImage('jpeg', 2001, 2000);
        $svg = $this->uploadedBytes('<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'vector.svg', 'image/svg+xml');
        $malformed = $this->uploadedBytes("\xff\xd8not-a-jpeg", 'broken.jpg', 'image/jpeg');
        $spoofed = $this->uploadedImage('jpeg', 32, 24, clientMime: 'text/plain');
        foreach ([$oversized, $tooManyPixels, $svg, $malformed, $spoofed] as $image) {
            $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
                ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $image])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('image');
        }

        [$gifOwner, , $gifMenuItemId] = $this->ownerCafeMenu();
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($gifOwner)
            ->post(route('owner.menu.media.store', ['id' => $gifMenuItemId]), ['image' => $this->uploadedGif()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->assertDatabaseCount('media_assets', 0);
        $this->assertSame([], Storage::disk('media')->allFiles());
        $this->assertSame([], Storage::disk('media-staging')->allFiles());
    }

    public function test_failed_storage_and_database_replacements_preserve_previous_reference_and_objects(): void
    {
        [$owner, , $menuItemId] = $this->ownerCafeMenu();
        $this->upload($owner, $menuItemId, 'jpeg');
        $menuItem = DB::table('menu_items')->find($menuItemId);
        $previousAssetId = $menuItem->image_media_id;
        $previousAsset = MediaAsset::query()->findOrFail($previousAssetId);
        $blockingFile = $this->temporaryStorageRoot.'/not-a-directory';
        file_put_contents($blockingFile, 'disposable');
        config(['filesystems.disks.media.root' => $blockingFile.'/media']);
        Storage::forgetDisk('media');

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
            ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 40, 30)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');
        $this->assertSame($previousAssetId, DB::table('menu_items')->find($menuItemId)->image_media_id);
        $this->assertSame(MediaStatus::READY, $previousAsset->fresh()->status);
        $this->assertSame([], Storage::disk('media-staging')->allFiles());

        config(['filesystems.disks.media.root' => $this->temporaryStorageRoot.'/media']);
        Storage::forgetDisk('media');
        Event::listen('eloquent.creating: '.MediaAsset::class, static function (): void {
            throw new RuntimeException('Disposable media registry failure.');
        });
        try {
            $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
                ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('png', 40, 30)])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('image');
        } finally {
            Event::forget('eloquent.creating: '.MediaAsset::class);
        }

        $this->assertSame($previousAssetId, DB::table('menu_items')->find($menuItemId)->image_media_id);
        $this->assertSame(MediaStatus::READY, $previousAsset->fresh()->status);
        $this->assertDatabaseCount('media_assets', 1);
        $this->assertCount(1, Storage::disk('media')->allFiles());
    }

    public function test_owner_projection_keeps_legacy_fallback_and_menu_archive_blocks_public_delivery(): void
    {
        [$owner, $cafe, $menuItemId] = $this->ownerCafeMenu(['image' => '/legacy/menu-photo.webp']);
        $this->upload($owner, $menuItemId, 'webp');
        $menuItem = DB::table('menu_items')->find($menuItemId);
        $asset = MediaAsset::query()->findOrFail($menuItem->image_media_id);
        $visitor = User::factory()->create(['role' => 'visitor']);
        $url = route('media.menu-item.show', ['menuItem' => $menuItemId, 'mediaAsset' => $asset->getKey()], absolute: false);

        $this->actingAs($visitor)->get($url)->assertOk();
        DB::table('menu_items')->where('id', $menuItemId)->update(['archived_at' => now()]);
        $this->actingAs($visitor)->get($url)->assertNotFound();
        $this->actingAs($owner)->get($url)->assertOk();

        $menuData = app(OwnerDashboardPageData::class)->owner($owner)['menuItems'];
        $this->assertSame($url, collect($menuData)->firstWhere('id', $menuItemId)['image']);
        $this->assertSame('/legacy/menu-photo.webp', DB::table('menu_items')->find($menuItemId)->image);
        $this->assertSame(MediaStatus::READY, $asset->fresh()->status);
        $this->assertDatabaseHas('media_assets', ['id' => $asset->getKey(), 'cafe_id' => $cafe->id]);
    }

    public function test_combined_media_upload_limit_applies_across_menu_and_profile_routes(): void
    {
        [$owner, $cafe, $menuItemId] = $this->ownerCafeMenu();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
                ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage('jpeg', 12, 12)])
                ->assertOk();
        }

        $this->actingAs($owner)->post(route('owner.cafe.update'), [
            '_method' => 'patch',
            'name' => $cafe->name,
            'area' => $cafe->area,
            'address' => $cafe->address,
            'latitude' => $cafe->latitude,
            'longitude' => $cafe->longitude,
            'image' => $this->uploadedImage('jpeg', 12, 12),
        ])->assertTooManyRequests();
    }

    public function test_menu_media_migration_refuses_to_rollback_after_references_or_history_exist(): void
    {
        [$owner, $cafe, $menuItemId] = $this->ownerCafeMenu();
        $this->upload($owner, $menuItemId, 'png');
        $migration = require database_path('migrations/2026_12_17_190522_add_image_media_id_to_menu_items_table.php');

        try {
            $migration->down();
            $this->fail('Menu media references and retained media history must be protected from rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Menu image references exist', $exception->getMessage());
            $this->assertNotNull(DB::table('menu_items')->find($menuItemId)->image_media_id);
            $this->assertDatabaseHas('media_assets', ['cafe_id' => $cafe->id, 'uploaded_by' => $owner->id]);
        }
    }

    public function test_empty_responsive_variant_migration_can_roll_back_and_reapply(): void
    {
        $cleanupMigration = require database_path('migrations/2026_12_18_083630_create_media_cleanup_tables.php');
        $migration = require database_path('migrations/2026_12_17_210007_create_media_asset_variants_table.php');

        $cleanupMigration->down();
        try {
            $migration->down();
            $this->assertFalse(Schema::hasTable('media_asset_variants'));

            $migration->up();
            $this->assertTrue(Schema::hasTable('media_asset_variants'));
            $this->assertDatabaseCount('media_asset_variants', 0);
        } finally {
            $cleanupMigration->up();
        }
    }

    public function test_responsive_variant_migration_refuses_to_drop_registered_history(): void
    {
        [$owner, , $menuItemId] = $this->ownerCafeMenu();
        $this->upload($owner, $menuItemId, 'jpeg', 400, 240);
        $mediaId = DB::table('menu_items')->where('id', $menuItemId)->value('image_media_id');
        $this->assertDatabaseHas('media_asset_variants', ['media_asset_id' => $mediaId]);

        $migration = require database_path('migrations/2026_12_17_210007_create_media_asset_variants_table.php');
        try {
            $migration->down();
            $this->fail('Registered responsive variant history must survive migration rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('refusing to drop responsive media history', $exception->getMessage());
            $this->assertTrue(Schema::hasTable('media_asset_variants'));
            $this->assertDatabaseHas('media_asset_variants', ['media_asset_id' => $mediaId]);
        }
    }

    /** @return array{User, Cafe, int} */
    private function ownerCafeMenu(array $menuAttributes = []): array
    {
        [$owner, $cafe] = $this->ownerAndCafe();

        return [$owner, $cafe, $this->menuItem($cafe, $menuAttributes)];
    }

    /** @return array{User, Cafe} */
    private function ownerAndCafe(): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'email_verified_at' => now(), 'deactivated_at' => null]);
        $cafe = Cafe::factory()->for($owner, 'owner')->create([
            'verification_status' => CafeVerificationStatus::APPROVED->value,
            'archived_at' => null,
            'suspended_at' => null,
        ]);

        return [$owner, $cafe];
    }

    private function menuItem(Cafe $cafe, array $attributes = []): int
    {
        $now = now();
        $categoryId = DB::table('menu_categories')->insertGetId([
            'cafe_id' => $cafe->id,
            'name' => 'Minuman',
            'slug' => 'minuman-'.Str::lower(Str::random(8)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('menu_items')->insertGetId([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => 'Kopi Uji',
            'description' => 'Menu untuk pengujian.',
            'price' => 24000,
            'image' => '/images/cafe-placeholder.svg',
            'in_stock' => true,
            'barista_recommendation' => false,
            'serving_temperature' => 'hot',
            'created_at' => $now,
            'updated_at' => $now,
            ...$attributes,
        ]);
    }

    private function upload(User $owner, int $menuItemId, string $format, int $width = 60, int $height = 40): void
    {
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($owner)
            ->post(route('owner.menu.media.store', ['id' => $menuItemId]), ['image' => $this->uploadedImage($format, $width, $height)])
            ->assertOk();
    }

    private function uploadedImage(string $format, int $width, int $height, bool $transparent = false, string $clientMime = ''): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        if (! $image instanceof \GdImage) {
            throw new RuntimeException('Could not create disposable menu image fixture.');
        }

        if ($transparent) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            $color = imagecolorallocatealpha($image, 20, 40, 60, 127);
        } else {
            $color = imagecolorallocate($image, 86, 49, 31);
        }
        imagefill($image, 0, 0, $color);
        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 85),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 85),
        };
        $bytes = ob_get_clean();
        imagedestroy($image);
        if (! is_string($bytes)) {
            throw new RuntimeException('Could not encode disposable menu image fixture.');
        }

        return $this->uploadedBytes(
            $bytes,
            'menu.'.($format === 'jpeg' ? 'jpg' : $format),
            $clientMime !== '' ? $clientMime : match ($format) {
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'webp' => 'image/webp',
            },
        );
    }

    private function imageBytes(string $format, int $width, int $height): string
    {
        $upload = $this->uploadedImage($format, $width, $height);
        $bytes = file_get_contents((string) $upload->getRealPath());
        if ($bytes === false) {
            throw new RuntimeException('Could not read disposable menu image fixture.');
        }

        return $bytes;
    }

    private function uploadedGif(): UploadedFile
    {
        $image = imagecreatetruecolor(12, 12);
        ob_start();
        imagegif($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $this->uploadedBytes((string) $bytes, 'menu.gif', 'image/gif');
    }

    private function uploadedBytes(string $bytes, string $name, string $mime): UploadedFile
    {
        $path = $this->temporaryStorageRoot.'/'.(string) Str::ulid().'-'.$name;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, UPLOAD_ERR_OK, true);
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
