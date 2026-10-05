<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use App\Models\User;

/**
 * The plugin's permissions.
 *
 * Plugin permissions are named "{slug}.{ability}", so they never collide with
 * a core permission (core names never contain a dot). When the running
 * Inventoros cannot register plugin permissions (no register_permission()),
 * each ability falls back to the closest core permission, so the plugin stays
 * usable and never grants more than core already does.
 *
 * These permissions open the plugin's screens. Each entity also requires the
 * core permissions for the records it touches (see Entities\Entity), so the
 * plugin never lets anyone change or read more than core would.
 */
final class Permissions
{
    public const IMPORT = 'csv-import-export.import';

    public const EXPORT = 'csv-import-export.export';

    public const MANAGE_TEMPLATES = 'csv-import-export.manage_templates';

    public const SCHEDULE_EXPORTS = 'csv-import-export.schedule_exports';

    /**
     * Core permission used for each ability when plugin permissions are unavailable.
     *
     * @var array<string, string>
     */
    public const FALLBACKS = [
        self::IMPORT => 'import_data',
        self::EXPORT => 'export_data',
        self::MANAGE_TEMPLATES => 'import_data',
        self::SCHEDULE_EXPORTS => 'export_data',
    ];

    public static function canRegister(): bool
    {
        return function_exists('register_permission');
    }

    /**
     * @return array<string, array{0: string, 1: string}> name => [label, description]
     */
    public static function definitions(): array
    {
        return [
            self::IMPORT => ['Import CSV and XLSX files', 'Can import suppliers, customers, locations, stock levels and price lists from files'],
            self::EXPORT => ['Export CSV and XLSX files', 'Can export suppliers, customers, locations, stock levels and price lists to files'],
            self::MANAGE_TEMPLATES => ['Manage import mapping templates', 'Can save, rename and delete column-mapping templates'],
            self::SCHEDULE_EXPORTS => ['Schedule exports', 'Can create scheduled exports that are emailed or written to storage'],
        ];
    }

    /**
     * The permission name to check for an ability on this core.
     */
    public static function name(string $ability): string
    {
        return self::canRegister() ? $ability : self::FALLBACKS[$ability];
    }

    public static function import(): string
    {
        return self::name(self::IMPORT);
    }

    public static function export(): string
    {
        return self::name(self::EXPORT);
    }

    public static function manageTemplates(): string
    {
        return self::name(self::MANAGE_TEMPLATES);
    }

    public static function scheduleExports(): string
    {
        return self::name(self::SCHEDULE_EXPORTS);
    }

    public static function allows(?User $user, string $ability): bool
    {
        return $user !== null && $user->hasPermission(self::name($ability));
    }
}
