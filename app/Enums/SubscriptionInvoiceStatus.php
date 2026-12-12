<?php

namespace App\Enums;

enum SubscriptionInvoiceStatus: string
{
    case ISSUED = 'issued';
    case PAID = 'paid';
    case EXPIRED = 'expired';
    case VOIDED = 'voided';
    case RECONCILIATION_REQUIRED = 'reconciliation_required';
}
