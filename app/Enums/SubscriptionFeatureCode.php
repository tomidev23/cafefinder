<?php

namespace App\Enums;

enum SubscriptionFeatureCode: string
{
    case CAFE_PROFILE = 'cafe_profile';
    case MENU_MANAGEMENT = 'menu_management';
    case OPERATING_HOURS = 'operating_hours';
    case HOMEPAGE_SPOTLIGHT = 'homepage_spotlight';
    case MONTHLY_INSIGHTS = 'monthly_insights';
    case ACTIVE_SPOTLIGHT_SLOTS = 'active_spotlight_slots';
    case SEARCH_PRIORITY = 'search_priority';
    case WEEKLY_REPORTS = 'weekly_reports';
    case WEEKLY_INSIGHTS = 'weekly_insights';

    public function label(): string
    {
        return match ($this) {
            self::CAFE_PROFILE => 'Profil gerai',
            self::MENU_MANAGEMENT => 'Pengelolaan menu',
            self::OPERATING_HOURS => 'Jam operasional',
            self::HOMEPAGE_SPOTLIGHT => 'Sorotan halaman utama',
            self::MONTHLY_INSIGHTS => 'Insight bulanan',
            self::ACTIVE_SPOTLIGHT_SLOTS => 'Slot sorotan aktif',
            self::SEARCH_PRIORITY => 'Prioritas hasil pencarian',
            self::WEEKLY_REPORTS => 'Laporan mingguan',
            self::WEEKLY_INSIGHTS => 'Insight mingguan',
        };
    }
}
