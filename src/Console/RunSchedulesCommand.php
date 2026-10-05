<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Console;

use Illuminate\Console\Command;
use Inventoros\Plugins\CsvImportExport\Services\ScheduleRunner;

/**
 * Queues every scheduled export that is due. Scheduled every five minutes.
 */
final class RunSchedulesCommand extends Command
{
    protected $signature = 'csv-import-export:run-schedules';

    protected $description = 'Queue the scheduled CSV/XLSX exports that are due';

    public function handle(ScheduleRunner $runner): int
    {
        $count = $runner->dispatchDue();

        $this->info("Queued {$count} scheduled ".($count === 1 ? 'export' : 'exports').'.');

        return self::SUCCESS;
    }
}
