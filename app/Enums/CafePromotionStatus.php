<?php

namespace App\Enums;

enum CafePromotionStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case ACTIVE = 'active';
    case PAUSED = 'paused';
    case ENDED = 'ended';
    case CANCELED = 'canceled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::ENDED, self::CANCELED], true);
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, match ($this) {
            self::DRAFT => [self::SCHEDULED, self::ACTIVE, self::CANCELED],
            self::SCHEDULED => [self::ACTIVE, self::PAUSED, self::ENDED, self::CANCELED],
            self::ACTIVE => [self::PAUSED, self::ENDED, self::CANCELED],
            self::PAUSED => [self::ACTIVE, self::SCHEDULED, self::ENDED, self::CANCELED],
            self::ENDED, self::CANCELED => [],
        }, true);
    }
}
