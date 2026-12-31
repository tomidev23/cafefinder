<?php

namespace App\Services;

use App\Enums\SubscriptionPaymentApplicationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Facades\DB;

class ApplyVerifiedManualSubscriptionPayments
{
    public function __construct(private readonly SubscriptionPaymentApplication $application) {}

    /** @return array{checked: int, applied: int, deferred: int} */
    public function run(int $limit = 50): array
    {
        if ($limit < 1 || $limit > 250) {
            throw new \InvalidArgumentException('The limit must be between 1 and 250.');
        }
        abort_unless((bool) config('subscription_billing.enabled')
            && (bool) config('subscription_billing.manual_payments_enabled', false)
            && (bool) config('subscription_billing.manual_period_application_enabled', false), 503);

        $payments = SubscriptionPayment::query()
            ->with('invoice:id,period_starts_at')
            ->where('provider', 'manual_bank_transfer')
            ->where('payment_method', 'manual_bank_transfer')
            ->where('status', SubscriptionPaymentStatus::SUCCESSFUL->value)
            ->where('application_status', SubscriptionPaymentApplicationStatus::PENDING->value)
            ->whereNotNull('provider_transaction_id')
            ->whereNotNull('verified_at')
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNotNull('period_starts_at')->where('period_starts_at', '<=', now()))
            ->orderBy('id')->limit($limit)->get();

        $result = ['checked' => 0, 'applied' => 0, 'deferred' => 0];
        foreach ($payments as $payment) {
            $result['checked']++;
            $applied = DB::transaction(fn (): bool => $this->application
                ->applyPreviouslyVerifiedManualPayment((int) $payment->id), attempts: 3);
            $applied ? $result['applied']++ : $result['deferred']++;
        }

        return $result;
    }
}
