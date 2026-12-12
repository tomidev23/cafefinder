<?php

namespace App\Console\Commands;

use App\Services\CafePromotionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('cafe-promotions:process-lifecycle {--limit=100}')]
#[Description('Process scheduled cafe promotional placement transitions safely.')]
class ProcessCafePromotionLifecycle extends Command
{
    public function handle(CafePromotionService $promotions): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        $cursorKey = 'cafe-promotions.lifecycle-cursor';
        $cursor = (int) Cache::get($cursorKey, 0);
        $result = $promotions->processBatch($limit, $cursor);
        Cache::put($cursorKey, $result['cursor'], now()->addHours(6));

        $this->info('Processed '.$result['processed'].' cafe promotion groups.');

        return self::SUCCESS;
    }
}
