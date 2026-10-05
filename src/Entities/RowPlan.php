<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

/**
 * What one import row would do: create, update, leave unchanged, or nothing
 * (it has errors). Built the same way for the dry run and for the import, so
 * the preview and the result agree.
 */
final class RowPlan
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const UNCHANGED = 'unchanged';

    /** @var array<int, array{field: string|null, message: string}> */
    public array $errors = [];

    public string $action = self::UNCHANGED;

    /** The core record the row updates, when it updates one. */
    public mixed $target = null;

    /** @var array<string, mixed> Typed values the row writes. */
    public array $data = [];

    /** @var array<string, mixed> Anything else the entity resolved (ids, models). */
    public array $extra = [];

    public function error(?string $field, string $message): self
    {
        $this->errors[] = ['field' => $field, 'message' => $message];

        return $this;
    }

    public function failed(): bool
    {
        return $this->errors !== [];
    }
}
