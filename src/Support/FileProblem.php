<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use RuntimeException;

/**
 * Something is wrong with the file itself (empty, unreadable, too many
 * rows). Its message is shown to the person who uploaded it, and the job is
 * not retried: trying again would not help.
 */
final class FileProblem extends RuntimeException {}
