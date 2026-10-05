<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\FileProblem;
use Inventoros\Plugins\CsvImportExport\Support\PermissionLost;
use Throwable;

/**
 * Shared behaviour of the jobs that work on one run.
 *
 * - Carries only the run id, so nothing about the file sits in the queue.
 * - Unique per run while queued, and holds a lock while running, so two
 *   workers never work on the same run at once.
 * - Retries transient failures with a back-off; the work itself resumes where
 *   it stopped (see ImportProcessor). A run whose owner lost permission fails
 *   at once, without retrying.
 * - When the retries are used up the run is marked failed with a plain
 *   message; the full error goes to the log only.
 */
abstract class RunJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60];

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $runId) {}

    public function uniqueId(): string
    {
        return static::class.':'.$this->runId;
    }

    abstract protected function work(Run $run): void;

    public function handle(): void
    {
        $run = Run::query()->find($this->runId);
        if ($run === null) {
            return;
        }

        $lock = Cache::lock('plg:csv-import-export:run:'.$this->runId, $this->timeout + 60);
        if (! $lock->get()) {
            $this->release(30);

            return;
        }

        try {
            $this->work($run);
        } catch (PermissionLost|FileProblem $e) {
            $this->markFailed($e->getMessage());
            $this->fail($e);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null && ! $exception instanceof PermissionLost && ! $exception instanceof FileProblem) {
            Log::error('CSV Import/Export run failed', ['run_id' => $this->runId, 'error' => $exception->getMessage()]);
        }

        $message = $exception instanceof PermissionLost || $exception instanceof FileProblem
            ? $exception->getMessage()
            : 'Something went wrong while processing this file. Try again, or contact your administrator if it keeps happening.';

        $this->markFailed($message);
    }

    private function markFailed(string $message): void
    {
        Run::query()->whereKey($this->runId)
            ->where('status', '!=', Run::STATUS_COMPLETED)
            ->update(['status' => Run::STATUS_FAILED, 'message' => mb_substr($message, 0, 500), 'finished_at' => now(), 'updated_at' => now()]);
    }
}
