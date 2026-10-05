<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\User;
use Inventoros\Plugins\CsvImportExport\Models\Run;

/**
 * Everything an entity needs while it checks or imports the rows of one run:
 * who imports, into which organization, with which options, plus a memory of
 * the keys already seen in the file (to catch duplicates) and small lookup
 * caches.
 */
final class ImportContext
{
    /** @var array<string, int> match key => first line number that used it */
    private array $seen = [];

    /** @var array<string, mixed> */
    private array $cache = [];

    public function __construct(
        public readonly User $user,
        public readonly int $organizationId,
        public readonly Run $run,
    ) {}

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->run->option($key, $default);
    }

    /** Create and update, create only, or update only. */
    public function mode(): string
    {
        $mode = (string) $this->option('mode', 'create_update');

        return in_array($mode, ['create_update', 'create_only', 'update_only'], true) ? $mode : 'create_update';
    }

    /**
     * Remember a match key; returns the line that used it first, or null.
     */
    public function seen(string $key, int $line): ?int
    {
        $key = mb_strtolower($key);

        if (isset($this->seen[$key]) && $this->seen[$key] !== $line) {
            return $this->seen[$key];
        }

        $this->seen[$key] = $line;

        return null;
    }

    public function remember(string $key, callable $resolve): mixed
    {
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $resolve();
        }

        return $this->cache[$key];
    }

    public function forget(string $key): void
    {
        unset($this->cache[$key]);
    }
}
