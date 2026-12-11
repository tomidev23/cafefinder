<?php

namespace App\Enums;

enum SubscriptionStatus: string
{
    case PENDING_PAYMENT = 'pending_payment';
    case TRIALING = 'trialing';
    case ACTIVE = 'active';
    case PAST_DUE = 'past_due';
    case EXPIRED = 'expired';
    case CANCELED = 'canceled';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::PENDING_PAYMENT => [self::CANCELED],
            self::TRIALING => [self::EXPIRED],
            self::ACTIVE => [self::PAST_DUE, self::CANCELED],
            self::PAST_DUE => [self::EXPIRED],
            self::EXPIRED, self::CANCELED => [],
        }, true);
    }
}
