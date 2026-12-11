<?php

namespace App\Contracts;

use Carbon\CarbonImmutable;

/**
 * Internal billing boundary. Implementations must only be created after server-side
 * provider verification and invoice reconciliation; no HTTP route accepts this value.
 */
interface VerifiedSubscriptionPayment
{
    public function subscriptionId(): int;

    public function amountInRupiah(): int;

    public function currency(): string;

    public function paidAt(): CarbonImmutable;

    public function providerReference(): string;
}
