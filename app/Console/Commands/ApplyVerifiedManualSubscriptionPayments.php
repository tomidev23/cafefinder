<?php

namespace App\Console\Commands;

use App\Services\ApplyVerifiedManualSubscriptionPayments as ManualPaymentProcessor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Signature('subscriptions:apply-verified-manual-payments {--limit=50 : Maximum verified payments to apply} ')]
#[Description('Apply already bank-verified manual subscription payments whose invoiced period has begun. Never contacts a payment provider.')]
class ApplyVerifiedManualSubscriptionPayments extends Command
{
    public function handle(ManualPaymentProcessor $processor): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 250) {
            $this->error('The limit must be between 1 and 250.');

            return self::INVALID;
        }

        if (! (bool) config('subscription_billing.manual_period_application_enabled', false)) {
            $this->error('Manual future-period application is disabled. Explicitly enable SUBSCRIPTION_MANUAL_PERIOD_APPLICATION_ENABLED after operational review.');

            return self::FAILURE;
        }

        try {
            $result = $processor->run($limit);
        } catch (HttpExceptionInterface $exception) {
            $this->error('Manual payment processing is unavailable because required billing and feature gates are disabled.');

            return self::FAILURE;
        }

        Log::info('Verified manual subscription payment application batch completed.', $result);
        $this->info(sprintf('Checked %d, applied %d, deferred %d.', $result['checked'], $result['applied'], $result['deferred']));

        return self::SUCCESS;
    }
}
