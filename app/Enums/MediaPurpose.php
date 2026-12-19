<?php

namespace App\Enums;

enum MediaPurpose: string
{
    case CAFE_PROFILE = 'cafe_profile';
    case PROMOTION = 'promotion';
    case MENU_ITEM = 'menu_item';

    public function configurationKey(): string
    {
        return match ($this) {
            self::CAFE_PROFILE => 'profile',
            self::PROMOTION => 'promotion',
            self::MENU_ITEM => 'menu_item',
        };
    }

    public function objectDirectory(): string
    {
        return match ($this) {
            self::CAFE_PROFILE => 'profile',
            self::PROMOTION => 'promotions',
            self::MENU_ITEM => 'menus',
        };
    }
}
