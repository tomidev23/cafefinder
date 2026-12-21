<?php

namespace App\Enums;

enum PosPermission: string
{
    case TRANSACTIONS = 'transactions';
    case VERIFY_MERCHANT_PAYMENT = 'verify_merchant_payment';
    case RECEIPT = 'receipt';
    case DISCOUNTS = 'discounts';
    case CASH_DRAWER = 'cash_drawer';
    case REPORTS = 'reports';
    case RESERVATIONS = 'reservations';
    case VOID = 'void';

    /** @return list<string> */
    public static function cashierAssignableValues(): array
    {
        return array_values(array_diff(array_column(self::cases(), 'value'), [self::VOID->value]));
    }
}
