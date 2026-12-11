<?php

namespace App\Services\Admin;

use Carbon\CarbonImmutable;

class MonitoringPeriod
{
    /**
     * @param  array{period?: string, from?: string|null, to?: string|null}  $filters
     * @return array{from: string, to: string, startUtc: CarbonImmutable, endUtc: CarbonImmutable}
     */
    public function resolve(array $filters): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        [$start, $end] = match ($filters['period'] ?? '30d') {
            'today' => [$today, $today->endOfDay()],
            '7d' => [$today->subDays(6), $today->endOfDay()],
            'month' => [$today->startOfMonth(), $today->endOfDay()],
            'custom' => [
                CarbonImmutable::parse($filters['from'], 'Asia/Jakarta')->startOfDay(),
                CarbonImmutable::parse($filters['to'], 'Asia/Jakarta')->endOfDay(),
            ],
            default => [$today->subDays(29), $today->endOfDay()],
        };

        abort_if($start->diffInDays($end) > 366, 422, 'Rentang laporan maksimal 366 hari.');

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'startUtc' => $start->utc(),
            'endUtc' => $end->utc(),
        ];
    }
}
