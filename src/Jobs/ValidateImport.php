<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Jobs;

use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Services\ImportProcessor;

/**
 * Checks every row of an uploaded file (the dry run). Writes nothing but the row errors and the counts.
 */
final class ValidateImport extends RunJob
{
    protected function work(Run $run): void
    {
        app(ImportProcessor::class)->validate($run);
    }
}
