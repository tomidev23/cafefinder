<?php

namespace App\Enums;

enum CafeVerificationStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
}
