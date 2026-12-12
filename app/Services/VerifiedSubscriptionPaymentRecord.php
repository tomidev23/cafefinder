<?php

namespace App\Services;

use App\Contracts\VerifiedSubscriptionPayment;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use LogicException;

final readonly class VerifiedSubscriptionPaymentRecord implements VerifiedSubscriptionPayment
{
    public function __construct(private SubscriptionPayment $payment, private int $subscriptionIdentifier)
    {
        if ($payment->status->value !== 'successful'
            || $payment->verified_at === null
            || $payment->currency !== 'IDR'
            || $payment->provider_currency !== 'IDR'
            || $payment->provider_amount !== $payment->amount
            || $payment->provider_transaction_id === null
            || $payment->application_status === SubscriptionPaymentApplicationStatus::APPLIED
            || $subscriptionIdentifier < 1) {
            throw new LogicException('A verified subscription payment must come from the reconciled payment ledger.');
        }
    }

    public function subscriptionId(): int
    {
        return $this->subscriptionIdentifier;
    }

    public function amountInRupiah(): int
    {
        return (int) $this->payment->amount;
    }

    public function currency(): string
    {
        return (string) $this->payment->currency;
    }

    public function paidAt(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->payment->verified_at)->utc();
    }

    public function providerReference(): string
    {
        return (string) ($this->payment->provider_transaction_id ?: $this->payment->provider_order_id);
    }
}
