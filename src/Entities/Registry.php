<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\User;
use InvalidArgumentException;

/**
 * The entities this plugin moves in and out. Products, orders and users are
 * imported and exported by core Inventoros and are deliberately not here.
 */
final class Registry
{
    /** @var array<string, class-string<Entity>> */
    public const ENTITIES = [
        'suppliers' => SuppliersEntity::class,
        'customers' => CustomersEntity::class,
        'locations' => LocationsEntity::class,
        'stock_levels' => StockLevelsEntity::class,
        'price_lists' => PriceListsEntity::class,
    ];

    public const FORMATS = ['csv', 'xlsx'];

    public static function get(string $key): Entity
    {
        $class = self::ENTITIES[$key] ?? throw new InvalidArgumentException("Unknown entity \"{$key}\".");

        return app($class);
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::ENTITIES);
    }

    /**
     * What the user may do with each entity, for the pages.
     *
     * @return array<int, array{key: string, canImport: bool, canExport: bool, fields: array<int, array{name: string, type: string, required: bool}>, options: array<string, array<int, string>>}>
     */
    public static function describe(User $user, bool $mayImport, bool $mayExport): array
    {
        return array_map(function (string $key) use ($user, $mayImport, $mayExport) {
            $entity = self::get($key);

            return [
                'key' => $key,
                'canImport' => $mayImport && $entity->canImport($user),
                'canExport' => $mayExport && $entity->canExport($user),
                'fields' => array_map(fn (Field $field) => $field->toArray(), $entity->fields()),
                'options' => $entity->options(),
            ];
        }, self::keys());
    }
}
