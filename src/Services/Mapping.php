<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Services;

use Inventoros\Plugins\CsvImportExport\Entities\Entity;
use Inventoros\Plugins\CsvImportExport\Entities\Field;

/**
 * Column mappings: which column of the file feeds which field.
 *
 * A run stores its mapping by column position (field => index), so two
 * columns with the same header still work. A template stores it by header
 * text (field => header), so it applies to any file with the same headers in
 * any order.
 */
final class Mapping
{
    /**
     * Guess the mapping from the headers: the field name or a known alias.
     *
     * @param  array<int, string>  $headers
     * @return array<string, int>
     */
    public static function suggest(Entity $entity, array $headers): array
    {
        $mapping = [];
        $used = [];

        foreach ($entity->fields() as $field) {
            foreach ($headers as $index => $header) {
                if (! isset($used[$index]) && Field::normalise($header) === $field->name) {
                    $mapping[$field->name] = $index;
                    $used[$index] = true;

                    continue 2;
                }
            }
        }

        foreach ($entity->fields() as $field) {
            if (isset($mapping[$field->name])) {
                continue;
            }
            foreach ($headers as $index => $header) {
                if (! isset($used[$index]) && $field->matches($header)) {
                    $mapping[$field->name] = $index;
                    $used[$index] = true;
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Apply a template (field => header) to a file's headers.
     *
     * @param  array<string, string>  $template
     * @param  array<int, string>  $headers
     * @return array<string, int>
     */
    public static function fromTemplate(array $template, array $headers): array
    {
        $exact = [];
        $normalised = [];
        foreach ($headers as $index => $header) {
            $exact[$header][] = $index;
            $key = Field::normalise($header);
            if ($key !== '') {
                $normalised[$key][] = $index;
            }
        }

        $mapping = [];
        foreach ($template as $field => $header) {
            // A saved header has no position. Ask for manual mapping when
            // it cannot identify a unique column in this file.
            $matches = $exact[(string) $header] ?? $normalised[Field::normalise((string) $header)] ?? [];
            if (count($matches) === 1) {
                $mapping[(string) $field] = $matches[0];
            }
        }

        return $mapping;
    }

    /**
     * Turn a run mapping into a template mapping.
     *
     * @param  array<string, int>  $mapping
     * @param  array<int, string>  $headers
     * @return array<string, string>
     */
    public static function toTemplate(array $mapping, array $headers): array
    {
        $template = [];
        foreach ($mapping as $field => $index) {
            if (isset($headers[$index])) {
                $template[$field] = $headers[$index];
            }
        }

        return $template;
    }

    /**
     * Keep only known fields pointing at real columns.
     *
     * @param  array<mixed, mixed>  $input
     * @param  array<int, string>  $headers
     * @return array<string, int>
     */
    public static function clean(Entity $entity, array $input, array $headers): array
    {
        $mapping = [];
        foreach ($entity->fields() as $field) {
            $index = $input[$field->name] ?? null;
            if (! is_int($index) && ! (is_string($index) && ctype_digit($index))) {
                continue;
            }
            $index = (int) $index;
            if ($index >= 0 && $index < count($headers)) {
                $mapping[$field->name] = $index;
            }
        }

        return $mapping;
    }

    /**
     * Problems that stop a file from being checked: a required group with
     * none of its fields mapped.
     *
     * @param  array<string, int>  $mapping
     * @return array<int, string>
     */
    public static function problems(Entity $entity, array $mapping): array
    {
        $problems = [];
        foreach ($entity->mappingRules() as $group) {
            if (array_intersect($group, array_keys($mapping)) === []) {
                $problems[] = count($group) === 1
                    ? "Map a column to \"{$group[0]}\"."
                    : 'Map a column to one of: '.implode(', ', $group).'.';
            }
        }

        return $problems;
    }

    /**
     * The mapped cells of one row, by field name.
     *
     * @param  array<string, int>  $mapping
     * @param  array<int, string>  $row
     * @return array<string, string>
     */
    public static function values(array $mapping, array $row): array
    {
        $values = [];
        foreach ($mapping as $field => $index) {
            $values[$field] = (string) ($row[$index] ?? '');
        }

        return $values;
    }
}
