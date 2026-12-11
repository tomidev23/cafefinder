<?php

namespace App\Services;

use App\Enums\BillingInterval;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

class SubscriptionPeriod
{
    /**
     * Adds one calendar billing interval without overflowing into the next month.
     * A 31 January monthly start therefore ends on the last day of February.
     */
    public function end(CarbonImmutable $startsAt, BillingInterval $interval, ?int $billingAnchorDay = null): CarbonImmutable
    {
        $billingAnchorDay ??= $startsAt->day;

        if ($billingAnchorDay < 1 || $billingAnchorDay > 31) {
            throw new InvalidArgumentException('Billing anchor day must be between 1 and 31.');
        }

        $candidate = match ($interval) {
            BillingInterval::MONTHLY => $startsAt->addMonthNoOverflow(),
            BillingInterval::ANNUAL => $startsAt->addYearNoOverflow(),
        };

        return $candidate->day(min($billingAnchorDay, $candidate->daysInMonth));
    }
}
