<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMerchantQrisInstrumentRequest;
use App\Models\Cafe;
use App\Models\MerchantQrisInstrument;
use App\Models\User;
use App\Services\MerchantQrisConfiguration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MerchantQrisSettingsController extends Controller
{
    public function store(StoreMerchantQrisInstrumentRequest $request, MerchantQrisConfiguration $configuration): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        abort_unless($owner->role === 'owner' && $owner->deactivated_at === null, 403);
        $cafe = Cafe::query()->where('owner_id', $owner->getKey())->firstOrFail();
        Gate::forUser($owner)->authorize('manageMerchantPaymentSettings', $cafe);
        $validated = $request->validated();

        $configuration->uploadCandidate($cafe, $owner, $request->file('image'), [
            'merchantProfileId' => $validated['merchantProfileId'] ?? null,
            'providerLabel' => $validated['providerLabel'] ?? null,
            'registeredMerchantName' => $validated['registeredMerchantName'] ?? null,
            'outletLabel' => $validated['outletLabel'] ?? null,
            'merchantIdentifier' => $validated['merchantIdentifier'] ?? null,
        ]);

        return back()->with('status', 'QRIS tersimpan sebagai kandidat privat. Pembayaran QRIS belum diaktifkan.');
    }

    public function activate(Request $request, MerchantQrisInstrument $instrument, MerchantQrisConfiguration $configuration): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        abort_unless($owner->role === 'owner' && $owner->deactivated_at === null, 403);
        $cafe = Cafe::query()->where('owner_id', $owner->getKey())->firstOrFail();
        Gate::forUser($owner)->authorize('manageMerchantPaymentSettings', $cafe);
        $configuration->activate($cafe, $owner, $instrument);

        return back()->with('status', 'Konfigurasi QRIS tersimpan. Kepemilikan dan kesiapan pembayaran belum terverifikasi.');
    }

    public function revoke(Request $request, MerchantQrisInstrument $instrument, MerchantQrisConfiguration $configuration): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        abort_unless($owner->role === 'owner' && $owner->deactivated_at === null, 403);
        $cafe = Cafe::query()->where('owner_id', $owner->getKey())->firstOrFail();
        Gate::forUser($owner)->authorize('manageMerchantPaymentSettings', $cafe);
        $configuration->revoke($cafe, $owner, $instrument);

        return back()->with('status', 'Konfigurasi QRIS dicabut. Tindakan ini tidak membatalkan pembayaran pada jaringan merchant.');
    }

    public function preview(Request $request, MerchantQrisInstrument $instrument): StreamedResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 401);
        abort_unless($owner->role === 'owner' && $owner->deactivated_at === null, 403);
        $cafe = Cafe::query()->where('owner_id', $owner->getKey())->firstOrFail();
        Gate::forUser($owner)->authorize('viewMerchantQrisPreview', $cafe);
        $scopedInstrument = MerchantQrisInstrument::query()
            ->whereKey($instrument->getKey())
            ->where('cafe_id', $cafe->getKey())
            ->firstOrFail();
        abort_unless($scopedInstrument->storage_disk === 'merchant-qris', 404);

        $extension = match ($scopedInstrument->mime_type) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => abort(404),
        };
        $expectedKey = "cafes/{$cafe->getKey()}/{$scopedInstrument->getKey()}.{$extension}";
        abort_unless(hash_equals($expectedKey, $scopedInstrument->object_key), 404);

        $disk = Storage::disk('merchant-qris');
        $rootPath = rtrim($disk->path(''), DIRECTORY_SEPARATOR);
        $root = realpath($rootPath);
        $storageRoot = realpath(storage_path());
        abort_unless($root !== false && is_file($disk->path($expectedKey)), 404);
        abort_unless($storageRoot !== false && ! is_link($rootPath)
            && str_starts_with($root, $storageRoot.DIRECTORY_SEPARATOR), 404);
        $path = $root;
        foreach (explode('/', $expectedKey) as $segment) {
            $path .= DIRECTORY_SEPARATOR.$segment;
            abort_if(is_link($path), 404);
        }
        $realPath = realpath($disk->path($expectedKey));
        abort_unless($realPath !== false && str_starts_with($realPath, $root.DIRECTORY_SEPARATOR), 404);

        return $disk->response($expectedKey, "merchant-qris-preview.{$extension}", [
            'Content-Type' => $scopedInstrument->mime_type,
            'Content-Disposition' => "inline; filename=\"merchant-qris-preview.{$extension}\"",
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
