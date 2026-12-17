<?php

namespace App\Enums;

enum MediaPurpose: string
{
    case CAFE_PROFILE = 'cafe_profile';
    case PROMOTION = 'promotion';

    public function configurationKey(): string
    {
        return match ($this) {
            self::CAFE_PROFILE => 'profile',
            self::PROMOTION => 'promotion',
        };
    }

    public function objectDirectory(): string
    {
        return match ($this) {
            self::CAFE_PROFILE => 'profile',
            self::PROMOTION => 'promotions',
        };
    }
}
