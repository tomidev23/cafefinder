<?php

namespace App\Services\Admin;

use App\Enums\BillingInterval;
use App\Models\PlatformAuditLog;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageSubscriptionPlans
{
    /** @param array{name:string,eyebrow:string,description:string,sort_order:int,status:string} $data */
    public function updatePlan(SubscriptionPlan $plan, User $actor, array $data, string $reason): void
    {
        DB::transaction(function () use ($plan, $actor, $data, $reason): void {
            $locked = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $before = $locked->only(array_keys($data));
            $locked->fill($data)->save();
            PlatformAuditLog::query()->create(['actor_id' => $actor->id, 'action' => 'subscription.plan.updated', 'target_type' => SubscriptionPlan::class, 'target_id' => (string) $locked->id, 'metadata' => ['reason' => $reason, 'before' => $before, 'after' => $locked->only(array_keys($data)), 'effective_at' => now()->toISOString()]]);
        }, attempts: 3);
    }

    public function createPrice(SubscriptionPlan $plan, User $actor, string $interval, int $amount, ?string $effectiveAt, string $reason): SubscriptionPlanPrice
    {
        return DB::transaction(function () use ($plan, $actor, $interval, $amount, $effectiveAt, $reason): SubscriptionPlanPrice {
            $locked = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $start = $effectiveAt === null ? CarbonImmutable::now('UTC')->startOfSecond() : CarbonImmutable::parse($effectiveAt)->utc()->startOfSecond();
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            if ($effectiveAt !== null && $start->lessThan($now)) {
                throw ValidationException::withMessages(['effective_at' => 'The effective date must be now or in the future.']);
            }
            $prices = $locked->prices()->where('currency', 'IDR')->where('billing_interval', $interval)->where('is_available', true)->orderBy('effective_from')->get();
            $scheduled = $prices->first(fn (SubscriptionPlanPrice $price): bool => $price->effective_from->greaterThan($now));
            if ($scheduled !== null) {
                throw ValidationException::withMessages(['effective_at' => 'A price version already starts after this date.']);
            }
            $current = $prices->first(fn (SubscriptionPlanPrice $price): bool => $price->effective_from->lessThanOrEqualTo($start)
                && ($price->effective_until === null || $price->effective_until->greaterThan($start)));
            if ($current && $current->effective_from->equalTo($start)) {
                if ($effectiveAt === null) {
                    $start = $current->effective_from->copy()->addSecond();
                } else {
                    throw ValidationException::withMessages(['effective_at' => 'An effective price already exists at this instant.']);
                }
            }
            $version = (int) $locked->prices()->where('billing_interval', $interval)->max('version') + 1;
            if ($current) {
                $current->effective_until = $start;
                $current->save();
            }
            $price = $locked->prices()->create(['currency' => 'IDR', 'billing_interval' => BillingInterval::from($interval), 'version' => $version, 'amount' => $amount, 'effective_from' => $start, 'effective_until' => null, 'is_available' => true]);
            PlatformAuditLog::query()->create(['actor_id' => $actor->id, 'action' => 'subscription.price.version_created', 'target_type' => SubscriptionPlanPrice::class, 'target_id' => (string) $price->id, 'metadata' => ['reason' => $reason, 'plan_id' => $locked->id, 'interval' => $interval, 'previous_amount' => $current?->amount, 'new_amount' => $amount, 'version' => $version, 'effective_at' => $start->toISOString()]]);

            return $price;
        }, attempts: 3);
    }
}
