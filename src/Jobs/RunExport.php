<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Jobs;

use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Services\Exporter;

/**
 * Writes an export file.
 */
final class RunExport extends RunJob
{
    protected function work(Run $run): void
    {
        app(Exporter::class)->export($run);
    }
}
