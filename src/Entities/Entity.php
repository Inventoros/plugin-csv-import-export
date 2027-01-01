<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\User;
use Inventoros\Plugins\CsvImportExport\Support\CellSafety;

/**
 * A kind of record the plugin imports and exports.
 *
 * An import row goes through plan() (parse, validate, find the record it
 * matches, check permissions; never writes) and then apply() (writes through
 * the core models and services). The dry run only calls plan(); the import
 * calls plan() again for every row, inside the row's transaction, so a
 * record changed since the dry run is judged on its current state.
 *
 * Blank cells never erase stored values: on an update only the cells that
 * hold something are written.
 */
abstract class Entity
{
    abstract public function key(): string;

    /**
     * @return array<int, Field>
     */
    abstract public function fields(): array;

    /** Whether the user may import this entity at all (core permissions). */
    abstract public function canImport(User $user): bool;

    /** Whether the user may export this entity (core permissions). */
    abstract public function canExport(User $user): bool;

    /**
     * @param  array<string, string>  $values  mapped cells, by field name
     */
    abstract public function plan(array $values, int $line, ImportContext $context): RowPlan;

    /**
     * Write one planned row. Runs inside the row's database transaction.
     *
     * @return 'created'|'updated'|'unchanged'|'held'
     */
    abstract public function apply(RowPlan $plan, ImportContext $context): string;

    /**
     * @return array<int, string>
     */
    abstract public function exportHeaders(): array;

    /**
     * @return iterable<array<int, mixed>>
     */
    abstract public function exportRows(User $user): iterable;

    /**
     * Import options shown on the mapping screen: name => allowed values,
     * the first being the default.
     *
     * @return array<string, array<int, string>>
     */
    public function options(): array
    {
        return ['mode' => ['create_update', 'create_only', 'update_only']];
    }

    /**
     * One example data row for the sample file, in exportHeaders() order.
     *
     * @return array<int, string>
     */
    abstract public function sampleRow(): array;

    /**
     * Fields that must be mapped before a file can be checked: each group
     * needs at least one of its fields mapped.
     *
     * @return array<int, array<int, string>>
     */
    abstract public function mappingRules(): array;

    public function field(string $name): ?Field
    {
        foreach ($this->fields() as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Parse every present cell into $plan->data, recording errors.
     *
     * @param  array<string, string>  $values
     */
    protected function parseAll(array $values, RowPlan $plan): void
    {
        foreach ($this->fields() as $field) {
            if (! array_key_exists($field->name, $values)) {
                continue;
            }

            $parsed = $this->parse($field, $values[$field->name], $plan);
            if ($parsed !== null) {
                $plan->data[$field->name] = $parsed;
            }
        }
    }

    /**
     * The typed value of one cell, or null when the cell is blank or invalid
     * (an invalid cell adds an error to the plan).
     */
    protected function parse(Field $field, ?string $raw, RowPlan $plan): mixed
    {
        $raw = $raw === null ? '' : trim($raw);

        if ($raw === '') {
            return null;
        }

        switch ($field->type) {
            case Field::INTEGER:
                $clean = self::ungroup($raw);
                if (preg_match('/^[+-]?\d+(\.0+)?$/', $clean) !== 1) {
                    $plan->error($field->name, "\"{$raw}\" is not a whole number.");

                    return null;
                }
                $value = (int) $clean;
                // The core stores quantities, capacity and lead times in
                // integer columns. SQLite alone accepts wider values.
                if ($value < -2147483648 || $value > 2147483647) {
                    $plan->error($field->name, 'Must be between -2147483648 and 2147483647.');

                    return null;
                }
                if ($field->min !== null && $value < $field->min) {
                    $plan->error($field->name, "Must be at least {$field->min}.");

                    return null;
                }

                return $value;

            case Field::DECIMAL:
                $clean = self::ungroup((string) preg_replace('/^([+-]?)\$\s*/', '$1', $raw));
                if (! is_numeric($clean) || ! is_finite((float) $clean)) {
                    $plan->error($field->name, "\"{$raw}\" is not a number.");

                    return null;
                }
                if ($field->min !== null && (float) $clean < $field->min) {
                    $plan->error($field->name, "Must be at least {$field->min}.");

                    return null;
                }

                $amount = round((float) $clean, 2);
                if ($field->maxAmount !== null && $amount > $field->maxAmount) {
                    $plan->error($field->name, "Must be at most {$field->maxAmount}.");

                    return null;
                }

                return number_format($amount, 2, '.', '');

            case Field::BOOLEAN:
                $value = strtolower($raw);
                if (in_array($value, ['1', 'true', 'yes', 'y', 'active', 'on'], true)) {
                    return true;
                }
                if (in_array($value, ['0', 'false', 'no', 'n', 'inactive', 'off'], true)) {
                    return false;
                }
                $plan->error($field->name, "\"{$raw}\" is not yes or no.");

                return null;

            case Field::EMAIL:
                $value = CellSafety::sanitiseText($raw);
                if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || mb_strlen((string) $value) > $field->max) {
                    $plan->error($field->name, "\"{$raw}\" is not a valid email address.");

                    return null;
                }

                return mb_strtolower((string) $value);

            case Field::URL:
                $value = (string) CellSafety::sanitiseText($raw);
                if (! preg_match('#^https?://#i', $value)) {
                    $value = 'https://'.$value;
                }
                if (filter_var($value, FILTER_VALIDATE_URL) === false || mb_strlen($value) > $field->max) {
                    $plan->error($field->name, "\"{$raw}\" is not a valid web address.");

                    return null;
                }

                return $value;

            case Field::CURRENCY:
                $value = strtoupper($raw);
                if (preg_match('/^[A-Z]{3}$/', $value) !== 1) {
                    $plan->error($field->name, "\"{$raw}\" is not a three-letter currency code.");

                    return null;
                }

                return $value;

            default:
                $value = (string) CellSafety::sanitiseText($raw);
                if ($value === '') {
                    return null;
                }
                if (mb_strlen($value) > $field->max) {
                    $plan->error($field->name, "Longer than {$field->max} characters.");

                    return null;
                }

                return $value;
        }
    }

    /**
     * Strip only complete thousands groups. In particular a decimal comma
     * must not turn 4,25 into a price of 425 or 1,5 into a count of 15.
     */
    private static function ungroup(string $number): string
    {
        if (preg_match('/^[+-]?[1-9]\d{0,2}([, ])\d{3}(?:\1\d{3})*(?:\.\d+)?$/D', $number, $parts) === 1) {
            return str_replace($parts[1], '', $number);
        }

        return $number;
    }

    /**
     * Check required fields for a row that creates a record.
     */
    protected function requireForCreate(RowPlan $plan): void
    {
        foreach ($this->fields() as $field) {
            if ($field->required && ! array_key_exists($field->name, $plan->data)
                && ! $this->hasErrorFor($plan, $field->name)) {
                $plan->error($field->name, 'Required for a new record.');
            }
        }
    }

    protected function hasErrorFor(RowPlan $plan, string $field): bool
    {
        foreach ($plan->errors as $error) {
            if ($error['field'] === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fill only the attributes the row holds, and say whether that changes
     * anything.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function changes(object $model, array $attributes): bool
    {
        $model->fill($attributes);

        return $model->isDirty();
    }
}
