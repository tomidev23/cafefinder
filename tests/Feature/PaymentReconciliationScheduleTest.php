<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

class PaymentReconciliationScheduleTest extends TestCase
{
    public function test_payment_reconciliation_schedule_is_disabled_by_default(): void
    {
        $this->assertFalse(config('subscription_billing.reconciliation_schedule_enabled'));
        $this->assertFalse($this->event('subscriptions:reconcile-payments')->filtersPass($this->app));
    }

    public function test_payment_reconciliation_schedule_can_be_explicitly_disabled_without_provider_requests(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        config(['subscription_billing.reconciliation_schedule_enabled' => false]);

        $this->assertFalse($this->event('subscriptions:reconcile-payments')->filtersPass($this->app));
        Http::assertNothingSent();
    }

    public function test_payment_reconciliation_schedule_can_be_enabled_independently_of_checkout(): void
    {
        config([
            'subscription_billing.reconciliation_schedule_enabled' => true,
            'subscription_billing.enabled' => false,
            'subscription_billing.midtrans.live_payments_enabled' => false,
        ]);

        $this->assertTrue($this->event('subscriptions:reconcile-payments')->filtersPass($this->app));
    }

    public function test_missing_reconciliation_schedule_configuration_fails_closed(): void
    {
        $this->app['config']->offsetUnset('subscription_billing.reconciliation_schedule_enabled');

        $this->assertFalse($this->event('subscriptions:reconcile-payments')->filtersPass($this->app));
    }

    public function test_subscription_and_promotion_lifecycle_schedules_remain_unconditional(): void
    {
        config(['subscription_billing.reconciliation_schedule_enabled' => false]);

        $this->assertTrue($this->event('subscriptions:process-lifecycle')->filtersPass($this->app));
        $this->assertTrue($this->event('cafe-promotions:process-lifecycle')->filtersPass($this->app));
    }

    private function event(string $command): Event
    {
        foreach (Schedule::events() as $event) {
            if (is_string($event->command) && str_contains($event->command, $command)) {
                return $event;
            }
        }

        $this->fail('Scheduled command was not registered: '.$command);
    }
}
