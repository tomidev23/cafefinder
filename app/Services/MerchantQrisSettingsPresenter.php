<?php

namespace App\Services;

use App\Models\Cafe;
use App\Models\CafeMerchantPaymentProfile;
use App\Models\MerchantQrisInstrument;

class MerchantQrisSettingsPresenter
{
    public function __construct(private readonly SubscriptionEntitlementService $entitlements) {}

    /** @return array<string, mixed> */
    public function forCafe(Cafe $cafe): array
    {
        $subscription = $this->entitlements->forCafe($cafe);
        $instruments = MerchantQrisInstrument::query()
            ->with('merchantProfile:id,provider_label,registered_merchant_name,outlet_label,merchant_identifier,ownership_status,provider_authorization_status')
            ->where('cafe_id', $cafe->getKey())
            ->latest('created_at')
            ->limit(25)
            ->get();
        $current = $instruments->first(fn (MerchantQrisInstrument $instrument): bool => $instrument->configuration_status === 'current');
        $plan = $subscription['plan'] ?? null;
        $isGrowthTrial = $plan === 'growth' && ($subscription['status'] ?? null) === 'trialing';
        $ownershipVerified = CafeMerchantPaymentProfile::query()
            ->where('cafe_id', $cafe->getKey())
            ->where('ownership_status', 'verified')
            ->exists();
        $futurePlanEligible = in_array($plan, ['growth', 'pro'], true)
            && in_array($subscription['status'] ?? null, ['active', 'past_due'], true);

        if ($isGrowthTrial) {
            $futurePlanEligible = $ownershipVerified;
        }

        return [
            'cashPaymentsAvailable' => true,
            'paymentIssuanceEnabled' => false,
            'futurePlanEligible' => $futurePlanEligible,
            'subscription' => [
                'plan' => $plan,
                'status' => $subscription['status'] ?? null,
                'gracePeriodEligible' => (bool) ($subscription['gracePeriodEligible'] ?? false),
                'trialRequiresVerifiedMerchant' => $isGrowthTrial,
            ],
            'current' => $current instanceof MerchantQrisInstrument
                ? $this->presentInstrument($current)
                : null,
            'history' => $instruments->map(fn (MerchantQrisInstrument $instrument): array => $this->presentInstrument($instrument))->values()->all(),
            'messages' => [
                'configuration' => 'Konfigurasi ini hanya menyimpan QRIS merchant. Pembayaran QRIS belum tersedia.',
                'ownership' => 'Kepemilikan merchant belum diverifikasi secara independen.',
                'structure' => 'QRIS yang berhasil didekode belum divalidasi terhadap spesifikasi QRIS resmi.',
                'providerAuthorization' => 'Izin provider untuk menampilkan ulang QRIS ini belum dibuktikan.',
            ],
            'qrDecoderConfigured' => (bool) config('merchant_qris.decoder.enabled', false),
        ];
    }

    /** @return array<string, mixed> */
    private function presentInstrument(MerchantQrisInstrument $instrument): array
    {
        $profile = $instrument->merchantProfile;

        return [
            'id' => (string) $instrument->getKey(),
            'profileId' => (string) $instrument->merchant_profile_id,
            'version' => (int) $instrument->instrument_version,
            'status' => $instrument->configuration_status,
            'mimeType' => $instrument->mime_type,
            'sizeBytes' => (int) $instrument->size_bytes,
            'createdAt' => $instrument->created_at?->toISOString(),
            'activatedAt' => $instrument->activated_at?->toISOString(),
            'revokedAt' => $instrument->revoked_at?->toISOString(),
            'previewUrl' => route('owner.payment-settings.qris.preview', ['instrument' => $instrument->getKey()], absolute: false),
            'structuralValidationStatus' => $instrument->structural_validation_status,
            'qrDecodingStatus' => $instrument->qr_decoding_status,
            'qrDecoderVersion' => $instrument->qr_decoder_version,
            'qrDecodedAt' => $instrument->qr_decoded_at?->toISOString(),
            'ownershipStatus' => $profile?->ownership_status ?? 'unverified',
            'providerAuthorizationStatus' => $profile?->provider_authorization_status ?? 'unproven',
            'providerLabel' => $profile?->provider_label,
            'registeredMerchantName' => $profile?->registered_merchant_name,
            'outletLabel' => $profile?->outlet_label,
            'merchantIdentifier' => $profile?->merchant_identifier,
        ];
    }
}
