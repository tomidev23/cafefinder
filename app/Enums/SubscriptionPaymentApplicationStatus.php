<?php

namespace App\Enums;

enum SubscriptionPaymentApplicationStatus: string
{
    case PENDING = 'pending';
    case APPLIED = 'applied';
    case RECONCILIATION_REQUIRED = 'reconciliation_required';
}
