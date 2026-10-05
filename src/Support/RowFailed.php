<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use RuntimeException;

/**
 * One import row could not be applied. The row's transaction is rolled back
 * and the message is recorded against the row; the import goes on.
 */
final class RowFailed extends RuntimeException
{
    public function __construct(public readonly ?string $field, string $message)
    {
        parent::__construct($message);
    }
}
