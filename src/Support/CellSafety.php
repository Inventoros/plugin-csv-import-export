<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

/**
 * Keeps spreadsheet formulas out of files, in both directions.
 *
 * Spreadsheet apps evaluate a cell whose first character is =, +, -, @, a
 * tab, a carriage return or a NUL. A value a tenant typed (a supplier name, a
 * note) could otherwise run a formula, fetch a remote payload or leak data
 * on the machine of whoever opens the export.
 *
 * - On export, a risky text cell is prefixed with a single quote, so the
 *   spreadsheet shows it as text. Plain numbers ("-12", "-3.50") are left
 *   alone: they cannot be formulas and must round-trip.
 * - On import, risky leading characters are stripped from text fields, so a
 *   formula is never stored and later exported.
 */
final class CellSafety
{
    private const RISKY = ['=', '+', '-', '@', "\t", "\r", "\0"];

    public static function neutralise(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        if (! in_array($value[0], self::RISKY, true)) {
            return $value;
        }

        if (preg_match('/^[+-]?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return "'".$value;
    }

    /**
     * @param  array<int|string, mixed>  $row
     * @return array<int|string, mixed>
     */
    public static function neutraliseRow(array $row): array
    {
        return array_map(self::neutralise(...), $row);
    }

    /**
     * Clean a text cell on import. A leading apostrophe in front of a risky
     * character is the text marker an export adds, and is dropped. Values
     * made only of digits and phone punctuation ("+1 555 0100", "-12") keep
     * their sign: they cannot call a function. Anything else loses its risky
     * leading characters.
     */
    public static function sanitiseText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if (strlen($value) > 1 && $value[0] === "'" && in_array($value[1], self::RISKY, true)) {
            $value = substr($value, 1);
        }

        if (preg_match('#^[+-][0-9 ().\-/]+$#', $value) === 1) {
            return $value;
        }

        while ($value !== '' && in_array($value[0], self::RISKY, true)) {
            $value = substr($value, 1);
        }

        return trim($value);
    }
}
