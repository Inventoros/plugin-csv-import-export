<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

/**
 * One importable field of an entity.
 *
 * `type` decides how the cell is parsed: text, email, url, currency (three
 * letters), integer, decimal, boolean. `aliases` are other column headers that
 * map to this field automatically (compared lowercased, with spaces and
 * punctuation as underscores).
 */
final class Field
{
    public const TEXT = 'text';

    public const EMAIL = 'email';

    public const URL = 'url';

    public const CURRENCY = 'currency';

    public const INTEGER = 'integer';

    public const DECIMAL = 'decimal';

    public const BOOLEAN = 'boolean';

    /**
     * @param  array<int, string>  $aliases
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type = self::TEXT,
        public readonly bool $required = false,
        public readonly int $max = 255,
        public readonly array $aliases = [],
        public readonly ?int $min = null,
        public readonly ?float $maxAmount = null,
    ) {}

    public static function normalise(string $header): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '_', mb_strtolower(trim($header))), '_');
    }

    public function matches(string $header): bool
    {
        $header = self::normalise($header);

        return $header === $this->name || in_array($header, array_map(self::normalise(...), $this->aliases), true);
    }

    /**
     * @return array{name: string, type: string, required: bool}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'type' => $this->type, 'required' => $this->required];
    }
}
