<?php

namespace App\Console\Commands;

use App\Services\Media\MediaCleanupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('media:cleanup {--limit=100} {--execute} {--json}')]
#[Description('Evaluate observed media cleanup candidates; physical deletion requires --execute and explicit configuration.')]
class CleanupMediaStorage extends Command
{
    public function handle(MediaCleanupService $cleanup): int
    {
        $report = $cleanup->run(max(1, (int) $this->option('limit')), (bool) $this->option('execute'));

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('Media cleanup mode: '.$report['mode']);
            $this->line('Execution enabled: '.($report['execution_enabled'] ? 'yes' : 'no'));
            $this->line('Candidates discovered: '.$report['candidates_discovered']);
            $this->line('Eligible candidates: '.$report['eligible_candidates']);
            $this->line('Skipped candidates: '.$report['skipped_candidates']);
            $this->line('Missing files: '.$report['missing_files']);
            $this->line('Estimated reclaimable bytes: '.$report['estimated_reclaimable_bytes']);
            $this->line('Actual reclaimed bytes: '.$report['actual_reclaimed_bytes']);
            $this->line('Errors: '.$report['errors']);
            $this->line('Remaining candidates: '.$report['remaining_candidates']);
            foreach ($report['skip_reasons'] as $reason => $count) {
                $this->comment($reason.': '.$count);
            }
            $this->comment($report['message']);
        }

        return $this->option('execute') && ! $report['execution_enabled'] ? self::FAILURE : self::SUCCESS;
    }
}
