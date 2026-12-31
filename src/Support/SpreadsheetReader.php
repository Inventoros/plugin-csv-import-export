<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/**
 * Reads uploaded CSV and XLSX files without holding them in memory.
 *
 * Every import is first copied to a "working copy": UTF-8, comma separated,
 * no byte-order mark, one header line. CSV uploads are streamed line by line
 * (the delimiter is detected from the header: comma, semicolon, tab or pipe;
 * Windows-1252 text is converted). XLSX uploads are read in chunks of rows
 * from the first worksheet, values only: formulas are never calculated, the
 * value Excel cached for them is used instead.
 */
final class SpreadsheetReader
{
    private const XLSX_CHUNK = 2000;

    /**
     * The header and the first few data rows, for the mapping screen.
     *
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    public static function preview(string $path, string $format, int $rows = 5): array
    {
        $lines = [];
        foreach (self::raw($path, $format, $rows + 1) as $line) {
            $lines[] = $line;
        }

        if ($lines === []) {
            throw new FileProblem('The file is empty.');
        }

        $headers = self::headers(array_shift($lines));

        return [
            'headers' => $headers,
            'rows' => array_map(fn (array $line) => array_slice(array_pad($line, count($headers), ''), 0, count($headers)), $lines),
        ];
    }

    /**
     * Write the working copy of an upload and return its number of data rows.
     *
     * @throws FileProblem when the file is empty, has no header or has too many rows
     */
    public static function toWorkingCopy(string $source, string $format, string $target): int
    {
        @mkdir(dirname($target), 0775, true);
        $out = fopen($target, 'wb');
        if ($out === false) {
            throw new FileProblem('Could not write the working copy of the import.');
        }

        $count = -1;

        try {
            foreach (self::raw($source, $format) as $line) {
                if ($count === -1) {
                    $line = self::headers($line);
                    if (array_filter($line, fn ($cell) => $cell !== '') === []) {
                        throw new FileProblem('The first row must name the columns.');
                    }
                } elseif (self::blank($line)) {
                    continue;
                }

                if ($count >= Files::MAX_ROWS) {
                    throw new FileProblem('The file has more than '.Files::MAX_ROWS.' rows. Split it into smaller files.');
                }

                fputcsv($out, $line, ',', '"', '');
                $count++;
            }
        } finally {
            fclose($out);
        }

        if ($count === -1) {
            throw new FileProblem('The file is empty.');
        }

        return $count;
    }

    /**
     * Data rows of a working copy, keyed by their line number in the file
     * (the header is line 1).
     *
     * @return Generator<int, array<int, string>>
     */
    public static function rows(string $workingCopy, int $skip = 0): Generator
    {
        $handle = fopen($workingCopy, 'rb');
        if ($handle === false) {
            throw new FileProblem('The working copy of the import is missing.');
        }

        try {
            fgetcsv($handle, null, ',', '"', '');
            $line = 1;
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $line++;
                if ($line - 1 <= $skip) {
                    continue;
                }
                yield $line => array_map(fn ($cell) => (string) $cell, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return Generator<int, array<int, string>>
     */
    private static function raw(string $path, string $format, ?int $limit = null): Generator
    {
        return $format === 'xlsx' ? self::xlsx($path, $limit) : self::csv($path, $limit);
    }

    /**
     * @return Generator<int, array<int, string>>
     */
    private static function csv(string $path, ?int $limit): Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new FileProblem('The file could not be opened.');
        }

        try {
            do {
                $first = fgets($handle);
                if ($first === false) {
                    return;
                }
                $header = self::stripBom($first);
            } while (trim($header) === '');
            if (preg_match('/^sep=([,;\t|])$/iD', rtrim($header, "\r\n"), $matches) === 1) {
                // Excel's separator directive is metadata, not a column.
                $delimiter = $matches[1];
            } else {
                $delimiter = self::delimiter(self::utf8($header));
                // Skip any BOM before parsing the first quoted header.
                fseek($handle, -strlen($header), SEEK_CUR);
            }

            $read = 0;
            while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                yield array_map(fn ($cell) => self::utf8((string) $cell), $row);
                if ($limit !== null && ++$read >= $limit) {
                    return;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return Generator<int, array<int, string>>
     */
    private static function xlsx(string $path, ?int $limit): Generator
    {
        $reader = new Xlsx;
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        try {
            $info = $reader->listWorksheetInfo($path)[0] ?? null;
        } catch (\Throwable) {
            throw new FileProblem('The XLSX file could not be read.');
        }

        if ($info === null) {
            return;
        }

        $lastRow = (int) $info['totalRows'];
        $lastColumn = (string) $info['lastColumnLetter'];
        $sheetName = (string) $info['worksheetName'];
        if ($limit !== null) {
            $lastRow = min($lastRow, $limit);
        }

        for ($start = 1; $start <= $lastRow; $start += self::XLSX_CHUNK) {
            $end = min($lastRow, $start + self::XLSX_CHUNK - 1);
            $filter = new class($start, $end) implements IReadFilter
            {
                public function __construct(private readonly int $start, private readonly int $end) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row >= $this->start && $row <= $this->end;
                }
            };

            $reader->setReadFilter($filter);
            $reader->setLoadSheetsOnly([$sheetName]);
            $book = $reader->load($path);
            $sheet = $book->getSheet(0);

            foreach ($sheet->getRowIterator($start, $end) as $row) {
                $cells = [];
                foreach ($row->getCellIterator('A', $lastColumn) as $cell) {
                    $value = $cell->getDataType() === DataType::TYPE_FORMULA
                        ? $cell->getOldCalculatedValue()
                        : $cell->getValue();
                    $cells[] = self::scalar($value);
                }
                yield $cells;
            }

            $book->disconnectWorksheets();
            unset($book, $sheet);
        }
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_float($value) && floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            is_float($value) => rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'),
            $value instanceof \Stringable, is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * @param  array<int, string|null>  $row
     * @return array<int, string>
     */
    private static function headers(array $row): array
    {
        $headers = array_map(fn ($cell) => trim((string) $cell), $row);

        while ($headers !== [] && end($headers) === '') {
            array_pop($headers);
        }

        return $headers;
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private static function blank(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function delimiter(string $line): string
    {
        $best = ',';
        $bestCount = 0;
        foreach ([',', ';', "\t", '|'] as $candidate) {
            $count = count(str_getcsv($line, $candidate, '"', ''));
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    private static function stripBom(string $value): string
    {
        return str_starts_with($value, "\xEF\xBB\xBF") ? substr($value, 3) : $value;
    }

    private static function utf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
