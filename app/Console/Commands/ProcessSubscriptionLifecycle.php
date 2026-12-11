<?php

namespace App\Console\Commands;

use App\Services\SubscriptionLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('subscriptions:process-lifecycle')]
#[Description('Process due subscription lifecycle transitions in bounded batches.')]
class ProcessSubscriptionLifecycle extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SubscriptionLifecycle $lifecycle): int
    {
        $transitions = $lifecycle->processDueTransitions();

        if ($transitions > 0) {
            Log::info('Subscription lifecycle batch completed.', ['transition_count' => $transitions]);
        }
        $this->info("Processed {$transitions} subscription lifecycle transition(s).");

        return self::SUCCESS;
    }
}
