<?php

namespace App\Console\Commands;

use App\Services\Media\MediaUsageService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('media:usage {--limit=100} {--json}')]
#[Description('Report registered media usage and bounded local storage capacity information.')]
class ShowMediaUsage extends Command
{
    public function handle(MediaUsageService $usage): int
    {
        $report = $usage->report(max(1, (int) $this->option('limit')));

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Registered media usage (logical database totals)');
        foreach ($report['registered_logical'] as $name => $value) {
            $this->line(str_replace('_', ' ', ucfirst($name)).': '.$value);
        }
        $this->line('Quota enforcement: disabled');
        $this->line('Filesystem capacity status: '.$report['capacity']['status']);
        if ($report['capacity']['media_disk_used_percent'] !== null) {
            $this->line('Media filesystem used: '.$report['capacity']['media_disk_used_percent'].'%');
        }
        $this->line('Bounded media file sample bytes: '.$report['bounded_physical_scan']['media_sampled_bytes']);
        $this->line('Bounded staging file sample bytes: '.$report['bounded_physical_scan']['staging_sampled_bytes']);
        foreach ($report['limitations'] as $limitation) {
            $this->comment($limitation);
        }

        return self::SUCCESS;
    }
}
