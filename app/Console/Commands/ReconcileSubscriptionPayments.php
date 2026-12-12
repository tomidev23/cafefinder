<?php

namespace App\Console\Commands;

use App\Services\SubscriptionPaymentReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('subscriptions:reconcile-payments {--limit=50 : Maximum payment attempts to reconcile} ')]
#[Description('Reconcile subscription payment attempts against Midtrans transaction status. No payment status is trusted from a browser. ')]
class ReconcileSubscriptionPayments extends Command
{
    public function handle(SubscriptionPaymentReconciler $reconciler): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 250) {
            $this->error('The limit must be between 1 and 250.');

            return self::INVALID;
        }

        $result = $reconciler->run($limit);
        Log::info('Subscription payment reconciliation batch completed.', $result);
        $this->info(sprintf(
            'Checked %d, applied %d, deferred %d, requiring review %d.',
            $result['checked'], $result['applied'], $result['deferred'], $result['review'],
        ));

        return self::SUCCESS;
    }
}
