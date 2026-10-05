<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Writes export files, CSV or XLSX, with every cell neutralised against
 * formula injection (CellSafety).
 *
 * CSV is streamed row by row (UTF-8 with a byte-order mark so Excel opens it
 * as UTF-8; fputcsv's escape character is disabled, so a backslash before a
 * quote cannot break out of a quoted cell). XLSX cells are written as typed
 * values: text as text, numbers as numbers; nothing is ever written as a
 * formula.
 */
final class SpreadsheetWriter
{
    /**
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     * @return int the number of data rows written
     */
    public static function write(string $path, string $format, array $headers, iterable $rows, ?callable $progress = null): int
    {
        @mkdir(dirname($path), 0775, true);

        return $format === 'xlsx'
            ? self::xlsx($path, $headers, $rows, $progress)
            : self::csv($path, $headers, $rows, $progress);
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    private static function csv(string $path, array $headers, iterable $rows, ?callable $progress): int
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not write the export file.');
        }

        $count = 0;

        try {
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CellSafety::neutraliseRow($headers), ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($handle, CellSafety::neutraliseRow(array_map(self::text(...), $row)), ',', '"', '');
                $count++;
                if ($progress !== null && $count % 500 === 0) {
                    $progress($count);
                }
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    private static function xlsx(string $path, array $headers, iterable $rows, ?callable $progress): int
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Export');

        $write = function (int $line, array $values) use ($sheet): void {
            foreach (array_values($values) as $index => $value) {
                $coordinate = Coordinate::stringFromColumnIndex($index + 1).$line;
                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit($coordinate, (string) CellSafety::neutralise(self::text($value)), DataType::TYPE_STRING);
                }
            }
        };

        $write(1, $headers);
        $count = 0;
        foreach ($rows as $row) {
            $count++;
            $write($count + 1, $row);
            if ($progress !== null && $count % 500 === 0) {
                $progress($count);
            }
        }

        $sheet->freezePane('A2');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $count;
    }

    private static function text(mixed $value): mixed
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'yes' : 'no',
            default => $value,
        };
    }
}
