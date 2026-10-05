<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Console;

use Illuminate\Console\Command;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\RunError;
use Inventoros\Plugins\CsvImportExport\Support\Files;

/**
 * Deletes the files of finished runs older than --days (uploads, working
 * copies, exports) and their row errors. The runs stay in the history with
 * their counts. Uploads that were never imported are removed with their run.
 * Scheduled daily.
 */
final class PruneCommand extends Command
{
    protected $signature = 'csv-import-export:prune {--days=30 : Keep files of this many days}';

    protected $description = 'Delete old CSV Import/Export files and row errors';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        if ($days < 1) {
            $this->error('--days must be 1 or more.');

            return self::INVALID;
        }

        $cutoff = now()->subDays($days);
        $pruned = 0;

        Run::query()
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('status', Run::ACTIVE)
            ->whereNotNull('file_path')
            ->orderBy('id')
            ->chunkById(200, function ($runs) use (&$pruned): void {
                foreach ($runs as $run) {
                    Files::delete($run->file_path);
                    Files::delete(Files::workingCopy($run));
                    RunError::query()->where('run_id', $run->id)->delete();

                    if (in_array($run->status, [Run::STATUS_UPLOADED, Run::STATUS_VALIDATED], true)) {
                        $run->delete();
                    } elseif ($run->file_path !== null) {
                        $run->forceFill(['file_path' => null])->save();
                    }

                    $pruned++;
                }
            });

        $this->info("Pruned {$pruned} ".($pruned === 1 ? 'run' : 'runs').'.');

        return self::SUCCESS;
    }
}
