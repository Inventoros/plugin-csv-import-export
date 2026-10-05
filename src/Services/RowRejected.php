<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Services;

use Inventoros\Plugins\CsvImportExport\Entities\RowPlan;
use RuntimeException;

/**
 * @internal A planned row had errors; carries them out of the transaction.
 */
final class RowRejected extends RuntimeException
{
    public function __construct(public readonly RowPlan $plan)
    {
        parent::__construct('Row rejected.');
    }
}
