<?php

namespace App\Enums;

enum SubscriptionPaymentMethod: string
{
    case QRIS = 'qris';
    case VIRTUAL_ACCOUNT = 'virtual_account';
}
