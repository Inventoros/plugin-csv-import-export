<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\CsvImportExport\Models\Schedule;
use Inventoros\Plugins\CsvImportExport\Services\ScheduleRunner;
use Throwable;

/**
 * Runs one scheduled export: export as the schedule's owner, then mail or
 * store the file. Unique per schedule while queued, so a schedule is never
 * exported twice at the same time. Not retried: a failed delivery is
 * recorded on the schedule and the next run tries again.
 */
final class RunScheduledExport implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $scheduleId) {}

    public function uniqueId(): string
    {
        return 'schedule:'.$this->scheduleId;
    }

    public function handle(ScheduleRunner $runner): void
    {
        $schedule = Schedule::query()->find($this->scheduleId);

        if ($schedule === null || ! $schedule->is_active) {
            return;
        }

        $runner->deliver($schedule);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Scheduled export failed', ['schedule_id' => $this->scheduleId, 'error' => $exception?->getMessage()]);

        Schedule::query()->whereKey($this->scheduleId)->update([
            'last_run_at' => now(),
            'last_status' => 'failed',
            'last_message' => 'The export could not be created. See the run history.',
            'updated_at' => now(),
        ]);
    }
}
