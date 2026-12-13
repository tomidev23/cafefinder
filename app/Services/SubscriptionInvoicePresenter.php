<?php

namespace App\Services;

use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;

class SubscriptionInvoicePresenter
{
    /** @return array<string, mixed> */
    public function invoice(SubscriptionInvoice $invoice, ?SubscriptionPayment $payment = null): array
    {
        return [
            'id' => (int) $invoice->id,
            'invoiceNumber' => $invoice->invoice_number,
            'purpose' => $invoice->purpose->value,
            'status' => $invoice->status->value,
            'plan' => [
                'slug' => $invoice->plan_slug_snapshot,
                'name' => $invoice->plan_name_snapshot,
                'priceVersion' => (int) $invoice->price_version_snapshot,
                'interval' => $invoice->billing_interval->value,
            ],
            'currency' => $invoice->currency,
            'subtotal' => (string) $invoice->subtotal_amount,
            'taxRateBasisPoints' => (int) $invoice->tax_rate_basis_points,
            'tax' => (string) $invoice->tax_amount,
            'total' => (string) $invoice->total_amount,
            'periodStartsAt' => $invoice->period_starts_at?->toISOString(),
            'periodEndsAt' => $invoice->period_ends_at?->toISOString(),
            'issuedAt' => $invoice->issued_at?->toISOString(),
            'dueAt' => $invoice->due_at?->toISOString(),
            'expiresAt' => $invoice->expires_at?->toISOString(),
            'paidAt' => $invoice->paid_at?->toISOString(),
            'voidedAt' => $invoice->voided_at?->toISOString(),
            'voidReasonCode' => $invoice->void_reason_code,
            'latestPayment' => $payment instanceof SubscriptionPayment ? $this->payment($payment) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function payment(SubscriptionPayment $payment): array
    {
        return [
            'id' => (int) $payment->id,
            'reference' => $payment->reference,
            'method' => $payment->payment_method,
            'status' => $payment->status->value,
            'applicationStatus' => $payment->application_status->value,
            'amount' => (string) $payment->amount,
            'currency' => $payment->currency,
            'createdAt' => $payment->created_at?->toISOString(),
            'expiresAt' => $payment->expires_at?->toISOString(),
            'verifiedAt' => $payment->verified_at?->toISOString(),
            'appliedAt' => $payment->subscription_applied_at?->toISOString(),
            'checkoutUrl' => $payment->status->value === 'pending' ? $payment->checkout_url : null,
        ];
    }
}
