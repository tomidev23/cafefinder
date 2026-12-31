<?php

namespace App\Enums;

enum SubscriptionPaymentMethod: string
{
    case QRIS = 'qris';
    case VIRTUAL_ACCOUNT = 'virtual_account';
    case MANUAL_BANK_TRANSFER = 'manual_bank_transfer';
}
