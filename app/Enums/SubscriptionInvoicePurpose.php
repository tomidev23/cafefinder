<?php

namespace App\Enums;

enum SubscriptionInvoicePurpose: string
{
    case INITIAL_PURCHASE = 'initial_purchase';
    case TRIAL_CONVERSION = 'trial_conversion';
    case RENEWAL = 'renewal';
    case REACTIVATION = 'reactivation';
    case SCHEDULED_PLAN_CHANGE = 'scheduled_plan_change';
}
