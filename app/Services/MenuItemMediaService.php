<?php

namespace App\Services;

use App\Enums\MediaPurpose;
use App\Enums\MediaStatus;
use App\Models\Cafe;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\MediaAssetStorage;
use App\Services\Media\MediaUploadFailed;
use App\Services\Media\PendingMediaObject;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MenuItemMediaService
{
    public function __construct(private readonly MediaAssetStorage $mediaStorage) {}

    /** @param array{name: string, category: string, price: int|float|string, description?: ?string, serving_temperature?: ?string, barista_recommendation?: bool, in_stock?: bool} $attributes */
    public function createWithImage(User $owner, Cafe $cafe, array $attributes, UploadedFile $upload): int
    {
        $pending = $this->mediaStorage->store($upload, MediaPurpose::MENU_ITEM, $cafe->getKey());

        try {
            return DB::transaction(function () use ($owner, $cafe, $attributes, $pending): int {
                [$lockedOwner, $lockedCafe] = $this->lockOwnerAndCafe($owner, $cafe->getKey());
                $this->assertCafeCanManageMenuMedia($lockedCafe);

                $categorySlug = Str::slug($attributes['category']) ?: 'menu';
                DB::table('menu_categories')->insertOrIgnore([
                    'cafe_id' => $lockedCafe->getKey(),
                    'name' => $attributes['category'],
                    'slug' => $categorySlug,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $categoryId = DB::table('menu_categories')
                    ->where('cafe_id', $lockedCafe->getKey())
                    ->where('slug', $categorySlug)
                    ->value('id');
                if ($categoryId === null) {
                    throw new ModelNotFoundException('The menu category could not be resolved.');
                }

                $now = now();
                $menuItemId = (int) DB::table('menu_items')->insertGetId([
                    'cafe_id' => $lockedCafe->getKey(),
                    'category_id' => $categoryId,
                    'name' => $attributes['name'],
                    'description' => $attributes['description'] ?? null,
                    'price' => $attributes['price'],
                    'image' => '/images/cafe-placeholder.svg',
                    'in_stock' => (bool) ($attributes['in_stock'] ?? true),
                    'barista_recommendation' => (bool) ($attributes['barista_recommendation'] ?? false),
                    'serving_temperature' => $attributes['serving_temperature'] ?? 'hot',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $asset = $this->createAsset($pending, $lockedCafe, $lockedOwner);
                $this->mediaStorage->registerVariants($asset, $pending);
                $updated = DB::table('menu_items')
                    ->where('id', $menuItemId)
                    ->where('cafe_id', $lockedCafe->getKey())
                    ->whereNull('archived_at')
                    ->update(['image_media_id' => $asset->getKey(), 'updated_at' => now()]);

                if ($updated !== 1) {
                    throw new ModelNotFoundException('The menu item could not be linked to its image.');
                }

                return $menuItemId;
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->mediaStorage->discardIfUnreferenced($pending);
            $this->rethrowOrWrap($exception, $pending->cafeId, $pending->id, null);
        }
    }

    public function replace(User $owner, int $menuItemId, UploadedFile $upload): MediaAsset
    {
        $cafe = Cafe::query()->where('owner_id', $owner->getKey())->first();
        if (! $cafe instanceof Cafe) {
            throw (new ModelNotFoundException)->setModel(Cafe::class);
        }
        $this->assertCafeCanManageMenuMedia($cafe);

        $menuItem = DB::table('menu_items')
            ->where('id', $menuItemId)
            ->where('cafe_id', $cafe->getKey())
            ->whereNull('archived_at')
            ->first(['id']);
        if ($menuItem === null) {
            throw (new ModelNotFoundException)->setModel('menu_items', [$menuItemId]);
        }

        $pending = $this->mediaStorage->store($upload, MediaPurpose::MENU_ITEM, $cafe->getKey());

        try {
            return DB::transaction(function () use ($owner, $cafe, $menuItemId, $pending): MediaAsset {
                [$lockedOwner, $lockedCafe] = $this->lockOwnerAndCafe($owner, $cafe->getKey());
                $this->assertCafeCanManageMenuMedia($lockedCafe);

                $lockedMenuItem = DB::table('menu_items')
                    ->where('id', $menuItemId)
                    ->where('cafe_id', $lockedCafe->getKey())
                    ->whereNull('archived_at')
                    ->lockForUpdate()
                    ->first();
                if ($lockedMenuItem === null) {
                    throw (new ModelNotFoundException)->setModel('menu_items', [$menuItemId]);
                }

                $oldMedia = $this->currentMedia($lockedMenuItem->image_media_id, $lockedCafe->getKey(), lock: true);
                $asset = $this->createAsset($pending, $lockedCafe, $lockedOwner);
                $this->mediaStorage->registerVariants($asset, $pending);
                $updated = DB::table('menu_items')
                    ->where('id', $menuItemId)
                    ->where('cafe_id', $lockedCafe->getKey())
                    ->whereNull('archived_at')
                    ->update(['image_media_id' => $asset->getKey(), 'updated_at' => now()]);
                if ($updated !== 1) {
                    throw (new ModelNotFoundException)->setModel('menu_items', [$menuItemId]);
                }

                if ($oldMedia instanceof MediaAsset) {
                    $oldMedia->forceFill([
                        'status' => MediaStatus::RETIRED,
                        'retired_at' => now(),
                        'replaced_by_id' => $asset->getKey(),
                    ])->save();
                }

                return $asset;
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->mediaStorage->discardIfUnreferenced($pending);
            $this->rethrowOrWrap($exception, $pending->cafeId, $pending->id, $menuItemId);
        }
    }

    public function remove(User $owner, int $menuItemId): void
    {
        DB::transaction(function () use ($owner, $menuItemId): void {
            $cafe = Cafe::query()->where('owner_id', $owner->getKey())->first();
            if (! $cafe instanceof Cafe) {
                throw (new ModelNotFoundException)->setModel(Cafe::class);
            }

            [, $lockedCafe] = $this->lockOwnerAndCafe($owner, $cafe->getKey());
            $this->assertCafeCanManageMenuMedia($lockedCafe);

            $menuItem = DB::table('menu_items')
                ->where('id', $menuItemId)
                ->where('cafe_id', $lockedCafe->getKey())
                ->whereNull('archived_at')
                ->lockForUpdate()
                ->first();
            if ($menuItem === null) {
                throw (new ModelNotFoundException)->setModel('menu_items', [$menuItemId]);
            }

            if ($menuItem->image_media_id === null) {
                return;
            }

            $oldMedia = $this->currentMedia($menuItem->image_media_id, $lockedCafe->getKey(), lock: true);
            DB::table('menu_items')
                ->where('id', $menuItemId)
                ->where('cafe_id', $lockedCafe->getKey())
                ->update(['image_media_id' => null, 'updated_at' => now()]);
            $oldMedia->forceFill(['status' => MediaStatus::RETIRED, 'retired_at' => now()])->save();
        }, attempts: 3);
    }

    /** @return array{User, Cafe} */
    private function lockOwnerAndCafe(User $owner, int|string $cafeId): array
    {
        $lockedOwner = User::query()
            ->whereKey($owner->getKey())
            ->where('role', 'owner')
            ->whereNull('deactivated_at')
            ->whereNotNull('email_verified_at')
            ->lockForUpdate()
            ->first();
        if (! $lockedOwner instanceof User) {
            throw new AuthorizationException('Owner account is not eligible to manage menu media.');
        }

        $lockedCafe = Cafe::query()
            ->whereKey($cafeId)
            ->where('owner_id', $lockedOwner->getKey())
            ->lockForUpdate()
            ->first();
        if (! $lockedCafe instanceof Cafe) {
            throw (new ModelNotFoundException)->setModel(Cafe::class);
        }

        return [$lockedOwner, $lockedCafe];
    }

    private function assertCafeCanManageMenuMedia(Cafe $cafe): void
    {
        if ($cafe->archived_at !== null || $cafe->suspended_at !== null) {
            throw ValidationException::withMessages([
                'image' => 'Gambar menu tidak dapat dikelola saat gerai diarsipkan atau ditangguhkan.',
            ]);
        }
    }

    private function createAsset(PendingMediaObject $pending, Cafe $cafe, User $owner): MediaAsset
    {
        return MediaAsset::query()->create([
            'id' => $pending->id,
            'cafe_id' => $cafe->getKey(),
            'uploaded_by' => $owner->getKey(),
            'purpose' => MediaPurpose::MENU_ITEM,
            'disk' => $pending->disk,
            'object_key' => $pending->objectKey,
            'mime_type' => $pending->mimeType,
            'size_bytes' => $pending->sizeBytes,
            'width' => $pending->width,
            'height' => $pending->height,
            'status' => MediaStatus::READY,
        ]);
    }

    private function currentMedia(int|string|null $mediaId, int|string $cafeId, bool $lock = false): ?MediaAsset
    {
        if ($mediaId === null) {
            return null;
        }

        $query = MediaAsset::query()
            ->whereKey($mediaId)
            ->where('cafe_id', $cafeId)
            ->where('purpose', MediaPurpose::MENU_ITEM->value)
            ->where('status', MediaStatus::READY->value);
        $asset = $lock ? $query->lockForUpdate()->first() : $query->first();
        if (! $asset instanceof MediaAsset) {
            throw ValidationException::withMessages([
                'image' => 'Gambar menu tersimpan tidak dapat diverifikasi. Hubungi dukungan sebelum mengubahnya.',
            ]);
        }

        return $asset;
    }

    private function rethrowOrWrap(Throwable $exception, int|string $cafeId, string $mediaId, ?int $menuItemId): never
    {
        if ($exception instanceof AuthorizationException
            || $exception instanceof ModelNotFoundException
            || $exception instanceof ValidationException) {
            throw $exception;
        }

        Log::warning('Menu item media database operation failed.', [
            'cafe_id' => $cafeId,
            'menu_item_id' => $menuItemId,
            'media_id' => $mediaId,
            'exception' => $exception::class,
        ]);

        throw new MediaUploadFailed('Gambar menu belum dapat disimpan. Gambar sebelumnya tetap digunakan.', previous: $exception);
    }
}
