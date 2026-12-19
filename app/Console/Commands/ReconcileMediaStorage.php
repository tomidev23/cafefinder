<?php

namespace App\Console\Commands;

use App\Services\Media\MediaReconciliationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('media:reconcile {--limit=100} {--asset-offset=0} {--media-offset=0} {--staging-offset=0} {--variant-offset=0} {--record-observations} {--json}')]
#[Description('Audit managed media, storage objects, and staging without deleting files.')]
class ReconcileMediaStorage extends Command
{
    public function handle(MediaReconciliationService $reconciliation): int
    {
        $report = $reconciliation->reconcile(
            max(1, (int) $this->option('limit')),
            (bool) $this->option('record-observations'),
            (int) $this->option('asset-offset'),
            (int) $this->option('media-offset'),
            (int) $this->option('staging-offset'),
            (int) $this->option('variant-offset'),
        );

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Media reconciliation: '.str_replace('-', ' ', $report['mode']));
        $this->line('Batch limit: '.$report['limit'].($report['truncated'] ? ' (report truncated)' : ''));
        foreach ($report['counts'] as $name => $count) {
            $this->line(str_replace('_', ' ', ucfirst($name)).': '.$count);
        }
        foreach ($report['filesystem'] as $name => $disk) {
            $this->line(ucfirst($name).' scan: '.$disk['files_returned'].' file(s), '.$disk['scanned_entries'].' entries'.($disk['truncated'] ? ', truncated' : ''));
        }
        $this->comment($report['message']);

        return self::SUCCESS;
    }
}
