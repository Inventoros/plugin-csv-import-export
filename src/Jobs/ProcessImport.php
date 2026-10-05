<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Jobs;

use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Services\ImportProcessor;

/**
 * Imports the rows of a checked file, one transaction per row; resumes after the last committed row on retry.
 */
final class ProcessImport extends RunJob
{
    protected function work(Run $run): void
    {
        app(ImportProcessor::class)->import($run);
    }
}
