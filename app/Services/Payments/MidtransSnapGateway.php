<?php

namespace App\Services\Payments;

use App\Contracts\GatewayCheckoutResult;
use App\Contracts\GatewayStatusResult;
use App\Contracts\SubscriptionPaymentGateway;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

class MidtransSnapGateway implements SubscriptionPaymentGateway
{
    public function createCheckout(SubscriptionPayment $payment, array $invoice): GatewayCheckoutResult
    {
        $productionMode = $this->isProduction();
        $livePaymentsEnabled = (bool) config('subscription_billing.midtrans.live_payments_enabled');

        if (($productionMode && (! $livePaymentsEnabled || app()->environment() !== 'production'))
            || (! $productionMode && app()->environment() === 'production')) {
            return new GatewayCheckoutResult(false, failureCode: 'production_payments_disabled');
        }

        $startTime = CarbonImmutable::now('Asia/Jakarta');
        $expiresAt = is_string($invoice['expires_at'] ?? null)
            ? CarbonImmutable::parse($invoice['expires_at'])->utc()
            : null;
        $remainingSeconds = $expiresAt === null ? 0 : $expiresAt->getTimestamp() - $startTime->getTimestamp();
        $durationMinutes = intdiv($remainingSeconds, 60);
        if ($durationMinutes < 1) {
            return new GatewayCheckoutResult(false, failureCode: 'invoice_expired');
        }

        $channels = $payment->payment_method === 'qris'
            ? ['other_qris']
            : ['permata_va', 'bca_va', 'bni_va', 'bri_va', 'cimb_va', 'danamon_va', 'bsi_va', 'seabank_va', 'saqu_va', 'echannel'];

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withBasicAuth($this->serverKey(), '')
                ->timeout((int) config('subscription_billing.http_timeout_seconds', 5))
                ->post($this->snapBaseUrl().'/snap/v1/transactions', [
                    'transaction_details' => [
                        'order_id' => $payment->provider_order_id,
                        'gross_amount' => (int) $payment->amount,
                    ],
                    'item_details' => [[
                        'id' => $invoice['invoice_number'],
                        'price' => (int) $payment->amount,
                        'quantity' => 1,
                        'name' => 'CafeFinder '.$invoice['plan_name_snapshot'].' '.$invoice['billing_interval'].' subscription',
                    ]],
                    'enabled_payments' => $channels,
                    'expiry' => [
                        'start_time' => $startTime->format('Y-m-d H:i:s O'),
                        'unit' => 'minutes',
                        'duration' => $durationMinutes,
                    ],
                ]);
        } catch (ConnectionException) {
            return new GatewayCheckoutResult(false, failureCode: 'provider_timeout', ambiguous: true);
        } catch (StrayRequestException $exception) {
            throw $exception;
        } catch (Throwable) {
            return new GatewayCheckoutResult(false, failureCode: 'provider_unavailable', ambiguous: true);
        }

        if (! $response->successful()) {
            return new GatewayCheckoutResult(
                false,
                failureCode: $response->status() >= 500 || $response->status() < 400
                    ? 'provider_unavailable'
                    : 'provider_rejected',
                ambiguous: $response->status() >= 500 || $response->status() < 400,
            );
        }

        $checkoutUrl = $response->json('redirect_url');
        if (! is_string($checkoutUrl) || ! $this->isAllowedCheckoutUrl($checkoutUrl)) {
            return new GatewayCheckoutResult(false, failureCode: 'invalid_provider_response', ambiguous: true);
        }

        return new GatewayCheckoutResult(true, $checkoutUrl);
    }

    public function transactionStatus(string $providerOrderId): GatewayStatusResult
    {
        try {
            $response = Http::acceptJson()
                ->withBasicAuth($this->serverKey(), '')
                ->timeout((int) config('subscription_billing.http_timeout_seconds', 5))
                ->get($this->coreBaseUrl().'/v2/'.rawurlencode($providerOrderId).'/status');
        } catch (ConnectionException) {
            return new GatewayStatusResult(false, false, failureCode: 'provider_timeout');
        } catch (StrayRequestException $exception) {
            throw $exception;
        } catch (Throwable) {
            return new GatewayStatusResult(false, false, failureCode: 'provider_unavailable');
        }

        if ($response->status() === 404) {
            return new GatewayStatusResult(false, true, failureCode: 'transaction_not_found');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            return new GatewayStatusResult(false, false, failureCode: 'provider_unavailable');
        }

        return new GatewayStatusResult(true, true, $response->json());
    }

    public function verifyNotification(array $notification): bool
    {
        $signature = $notification['signature_key'] ?? null;
        $orderId = $notification['order_id'] ?? null;
        $statusCode = $notification['status_code'] ?? null;
        $grossAmount = $notification['gross_amount'] ?? null;

        if (! is_string($signature) || ! is_string($orderId)
            || (! is_string($statusCode) && ! is_int($statusCode))
            || ! is_string($grossAmount)) {
            return false;
        }

        $signatureSecrets = array_filter([
            config('subscription_billing.midtrans.signature_secret_key'),
            config('subscription_billing.midtrans.previous_signature_secret_key'),
        ], fn (mixed $key): bool => is_string($key) && $key !== '');

        foreach ($signatureSecrets as $secret) {
            $expected = hash('sha512', $orderId.(string) $statusCode.$grossAmount.$secret);

            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function serverKey(): string
    {
        $key = config('subscription_billing.midtrans.server_key');
        if (! is_string($key) || $key === '') {
            throw new \RuntimeException('Midtrans server key is not configured.');
        }

        return $key;
    }

    private function isAllowedCheckoutUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = $this->isProduction() ? 'app.midtrans.com' : 'app.sandbox.midtrans.com';

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === $host
            && (! isset($parts['port']) || $parts['port'] === 443)
            && str_starts_with((string) ($parts['path'] ?? ''), '/snap/v2/vtweb/')
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    private function isProduction(): bool
    {
        return (bool) config('subscription_billing.midtrans.is_production');
    }

    private function snapBaseUrl(): string
    {
        return $this->isProduction() ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com';
    }

    private function coreBaseUrl(): string
    {
        return $this->isProduction() ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
    }
}
