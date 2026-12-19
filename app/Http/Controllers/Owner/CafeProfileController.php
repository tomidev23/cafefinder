<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use App\Models\User;
use App\Services\CafePromotionService;
use App\Services\Media\CafeProfileMediaService;
use App\Services\Media\MediaUploadFailed;
use App\Services\MenuItemMediaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CafeProfileController extends Controller
{
    /**
     * Update or create the authenticated owner's cafe profile.
     */
    public function updateProfile(Request $request, CafeProfileMediaService $profileMedia): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'area' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'maps_url' => ['nullable', 'url', 'max:500'],
            'wifi_speed' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'price_min' => ['nullable', 'integer', 'min:0'],
            'price_max' => ['nullable', 'integer', 'min:0'],
            'is_open' => ['boolean'],
            'coworking' => ['boolean'],
            'long_table' => ['boolean'],
            'smoking' => ['boolean'],
            'mushola' => ['boolean'],
            'image' => ['nullable', 'file', 'max:2048'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'object_key' => ['prohibited'],
            'disk' => ['prohibited'],
            'path' => ['prohibited'],
            'storage_path' => ['prohibited'],
            'profile_media_id' => ['prohibited'],
        ]);

        $cafe = $this->resolveOwnerCafe($owner);
        abort_unless($cafe, 404);

        $latitude = $validated['latitude'] ?? $cafe->latitude;
        $longitude = $validated['longitude'] ?? $cafe->longitude;

        if (array_key_exists('image_url', $validated) && $validated['image_url'] !== $cafe->image) {
            throw ValidationException::withMessages([
                'image_url' => 'URL gambar baru tidak diterima. Gunakan unggah gambar agar file dapat diperiksa dan diproses dengan aman.',
            ]);
        }

        if ($latitude === null || $longitude === null) {
            throw ValidationException::withMessages([
                'latitude' => 'Koordinat latitude dan longitude wajib diisi.',
                'longitude' => 'Koordinat latitude dan longitude wajib diisi.',
            ]);
        }

        $imagePath = $cafe->image ?? '/images/cafe-placeholder.svg';

        if ($request->hasFile('image')) {
            try {
                $profileMedia->replace($cafe, $owner, $request->file('image'));
            } catch (MediaUploadFailed $exception) {
                throw ValidationException::withMessages(['image' => $exception->getMessage()]);
            }

            $cafe->refresh();
            $imagePath = $cafe->image;
        }

        $attributes = [
            'name' => $validated['name'],
            'area' => $validated['area'],
            'address' => $validated['address'],
            'note' => $validated['note'] ?? null,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'maps_url' => $validated['maps_url'] ?? null,
            'wifi_speed' => $validated['wifi_speed'] ?? null,
            'price_min' => $validated['price_min'] ?? null,
            'price_max' => $validated['price_max'] ?? null,
            'is_open' => (bool) ($validated['is_open'] ?? true),
            'coworking' => (bool) ($validated['coworking'] ?? false),
            'long_table' => (bool) ($validated['long_table'] ?? false),
            'smoking' => (bool) ($validated['smoking'] ?? false),
            'mushola' => (bool) ($validated['mushola'] ?? false),
            'image' => $imagePath,
        ];

        $cafe->update($attributes);

        return back()->with('status', 'Profil kafe berhasil disimpan.');
    }

    /**
     * Store a new menu item for the owner's cafe.
     */
    public function storeMenuItem(Request $request, MenuItemMediaService $menuMedia): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 422, 'Silakan lengkapi profil kafe terlebih dahulu.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:500'],
            'serving_temperature' => ['nullable', 'in:hot,ice,warm'],
            'barista_recommendation' => ['boolean'],
            'in_stock' => ['boolean'],
            'image' => ['nullable', 'file', 'max:2048'],
            'cafe_id' => ['prohibited'],
            'menu_item_id' => ['prohibited'],
            'image_media_id' => ['prohibited'],
            'media_asset_id' => ['prohibited'],
            'purpose' => ['prohibited'],
            'object_key' => ['prohibited'],
            'disk' => ['prohibited'],
            'path' => ['prohibited'],
            'media_path' => ['prohibited'],
        ]);

        if ($request->hasFile('image')) {
            try {
                $menuMedia->createWithImage($owner, $cafe, $validated, $request->file('image'));
            } catch (MediaUploadFailed $exception) {
                throw ValidationException::withMessages(['image' => $exception->getMessage()]);
            }

            return back()->with('status', "Menu \"{$validated['name']}\" dan fotonya berhasil disimpan.");
        }

        $categorySlug = Str::slug($validated['category']) ?: 'menu';
        $categoryId = DB::table('menu_categories')
            ->where('cafe_id', $cafe->id)
            ->where('slug', $categorySlug)
            ->value('id');

        if (! $categoryId) {
            $categoryId = DB::table('menu_categories')->insertGetId([
                'cafe_id' => $cafe->id,
                'name' => $validated['category'],
                'slug' => $categorySlug,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('menu_items')->insert([
            'cafe_id' => $cafe->id,
            'category_id' => $categoryId,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price' => $validated['price'],
            'image' => '/images/cafe-placeholder.svg',
            'in_stock' => (bool) ($validated['in_stock'] ?? true),
            'barista_recommendation' => (bool) ($validated['barista_recommendation'] ?? false),
            'serving_temperature' => $validated['serving_temperature'] ?? 'hot',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('status', "Menu \"{$validated['name']}\" berhasil ditambahkan.");
    }

    /**
     * Delete a menu item belonging to the owner's cafe.
     */
    public function destroyMenuItem(Request $request, int $id): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        DB::transaction(function () use ($cafe, $id): void {
            $item = DB::table('menu_items')->where('id', $id)->where('cafe_id', $cafe->id)->lockForUpdate()->first(['id']);
            abort_unless($item, 404);

            DB::table('menu_items')->where('id', $id)->where('cafe_id', $cafe->id)
                ->update(['archived_at' => now(), 'updated_at' => now()]);
        });

        return back()->with('status', 'Item menu berhasil diarsipkan.');
    }

    public function archive(Request $request, CafePromotionService $promotions): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);

        DB::transaction(function () use ($owner, $promotions): void {
            User::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $cafe = Cafe::query()->where('owner_id', $owner->id)->lockForUpdate()->firstOrFail();

            if (DB::table('pos_sessions')->where('cafe_id', $cafe->id)->where('status', 'open')->exists()
                || DB::table('orders')->where('cafe_id', $cafe->id)->whereIn('status', ['held', 'pending'])->exists()
                || DB::table('reservations')->where('cafe_id', $cafe->id)->whereIn('status', ['pending', 'confirmed'])->exists()) {
                throw ValidationException::withMessages(['cafe' => 'Selesaikan shift, order aktif, dan reservasi yang menunggu sebelum mengarsipkan gerai.']);
            }

            if ($cafe->archived_at === null) {
                $cafe->forceFill(['archived_at' => now()])->save();
                $promotions->pauseCafe($cafe, 'cafe_ineligible', $owner);
            }
        }, attempts: 3);

        return back()->with('status', 'Gerai berhasil diarsipkan. Histori transaksi tetap tersimpan.');
    }

    /**
     * Store a new table for the owner's cafe.
     */
    public function storeTable(Request $request): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 422, 'Silakan lengkapi profil kafe terlebih dahulu.');

        $validated = $request->validate([
            'table_number' => ['required', 'string', 'max:20'],
            'capacity' => ['required', 'integer', 'min:1', 'max:30'],
            'zone_name' => ['required', 'string', 'max:80'],
            'status' => ['nullable', 'in:available,occupied'],
        ]);

        $zoneId = DB::table('table_zones')
            ->where('cafe_id', $cafe->id)
            ->where('name', $validated['zone_name'])
            ->value('id');

        if (! $zoneId) {
            $zoneId = DB::table('table_zones')->insertGetId([
                'cafe_id' => $cafe->id,
                'name' => $validated['zone_name'],
                'description' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $now = now();
        $existingTable = DB::table('cafe_tables')
            ->where('zone_id', $zoneId)
            ->where('table_number', $validated['table_number'])
            ->first(['id']);

        if ($existingTable) {
            DB::table('cafe_tables')
                ->where('id', $existingTable->id)
                ->update([
                    'capacity' => $validated['capacity'],
                    'status' => $validated['status'] ?? 'available',
                    'qr_active' => true,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('cafe_tables')->insert([
                'zone_id' => $zoneId,
                'table_number' => $validated['table_number'],
                'capacity' => $validated['capacity'],
                'status' => $validated['status'] ?? 'available',
                'qr_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return back()->with('status', "Meja #{$validated['table_number']} berhasil disimpan.");
    }

    /**
     * Delete a table belonging to the owner's cafe.
     */
    public function destroyTable(Request $request, int $id): RedirectResponse
    {
        $owner = $this->authorizeOwner($request);
        $cafe = $this->resolveOwnerCafe($owner);

        abort_unless($cafe, 404);

        $deleted = DB::table('cafe_tables')
            ->where('id', $id)
            ->whereIn('zone_id', function ($query) use ($cafe): void {
                $query->select('id')->from('table_zones')->where('cafe_id', $cafe->id);
            })
            ->delete();

        abort_unless($deleted > 0, 404);

        return back()->with('status', 'Meja berhasil dihapus.');
    }

    private function authorizeOwner(Request $request): User
    {
        $owner = $request->user();

        abort_unless($owner && $owner->role === 'owner', 403);

        return $owner;
    }

    private function resolveOwnerCafe(User $owner): ?Cafe
    {
        return $owner->ownedCafe()->first();
    }
}
