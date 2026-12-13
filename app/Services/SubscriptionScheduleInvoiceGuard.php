<?php

namespace App\Services;

use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use Illuminate\Validation\ValidationException;

class SubscriptionScheduleInvoiceGuard
{
    public function assertNoUnresolvedInvoiceForChange(Subscription $subscription): void
    {
        if ($subscription->current_period_ends_at === null) {
            return;
        }

        $hasUnresolvedInvoice = SubscriptionInvoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('period_starts_at', $subscription->current_period_ends_at)
            ->where(function ($query): void {
                $query->whereIn('status', [
                    SubscriptionInvoiceStatus::ISSUED->value,
                    SubscriptionInvoiceStatus::RECONCILIATION_REQUIRED->value,
                ])->orWhere(function ($paid): void {
                    $paid->where('status', SubscriptionInvoiceStatus::PAID->value)
                        ->whereHas('payments', fn ($payments) => $payments
                            ->where('status', SubscriptionPaymentStatus::SUCCESSFUL->value)
                            ->where('application_status', '!=', SubscriptionPaymentApplicationStatus::APPLIED->value));
                });
            })
            ->exists();

        if ($hasUnresolvedInvoice) {
            throw ValidationException::withMessages([
                'billing' => 'Invoice renewal yang diterbitkan harus dibayar atau direkonsiliasi sebelum jadwal paket dapat diubah.',
            ]);
        }
    }
}
