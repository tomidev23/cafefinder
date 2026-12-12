<?php

namespace App\Enums;

enum SubscriptionPaymentStatus: string
{
    case CREATING = 'creating';
    case PENDING = 'pending';
    case SUCCESSFUL = 'successful';
    case FAILED = 'failed';
    case EXPIRED = 'expired';
    case CANCELED = 'canceled';
    case RECONCILIATION_REQUIRED = 'reconciliation_required';
    case REFUNDED = 'refunded';
    case PARTIALLY_REFUNDED = 'partially_refunded';
}
