<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Services;

use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\ActingUser;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\PermissionLost;
use Inventoros\Plugins\CsvImportExport\Support\SpreadsheetWriter;

/**
 * Writes an export run's file, as the person who asked for it: only the rows
 * their permissions and warehouse access let them see. Running it again
 * rewrites the same file, so a retried job is harmless.
 */
final class Exporter
{
    public function export(Run $run): void
    {
        if ($run->status === Run::STATUS_COMPLETED) {
            return;
        }

        $user = PermissionLost::exporter($run);
        $entity = Registry::get($run->entity);

        ActingUser::run($user, function () use ($run, $user, $entity): void {
            $run->forceFill(['status' => Run::STATUS_EXPORTING, 'started_at' => now(), 'processed_rows' => 0, 'message' => null])->save();

            $path = Files::exportPath($run);
            $count = SpreadsheetWriter::write(
                Files::absolute($path),
                $run->format,
                $entity->exportHeaders(),
                $entity->exportRows($user),
                fn (int $written) => Run::query()->whereKey($run->id)->update(['processed_rows' => $written, 'updated_at' => now()]),
            );

            $run->forceFill([
                'status' => Run::STATUS_COMPLETED,
                'file_path' => $path,
                'total_rows' => $count,
                'processed_rows' => $count,
                'finished_at' => now(),
            ])->save();
        });
    }
}
