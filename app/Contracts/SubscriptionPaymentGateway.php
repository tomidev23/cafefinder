<?php

namespace App\Contracts;

use App\Models\SubscriptionPayment;

interface SubscriptionPaymentGateway
{
    /** @param array<string, mixed> $invoice */
    public function createCheckout(SubscriptionPayment $payment, array $invoice): GatewayCheckoutResult;

    public function transactionStatus(string $providerOrderId): GatewayStatusResult;

    public function verifyNotification(array $notification): bool;
}
