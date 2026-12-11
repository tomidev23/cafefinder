<?php

namespace App\Enums;

enum SubscriptionPlanStatus: string
{
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
}
