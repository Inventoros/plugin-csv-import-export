<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\Inventory\ProductLocation;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\WarehouseAccessService;

/**
 * Storage locations and bins (aisle, shelf, bin, capacity), matched by code.
 *
 * Needs Manage Locations both ways. Warehouse access applies: a user limited
 * to some warehouses can only create or change locations in those
 * warehouses, and only exports those.
 */
final class LocationsEntity extends Entity
{
    private const COLUMNS = ['code', 'name', 'warehouse_code', 'description', 'aisle', 'shelf', 'bin', 'capacity', 'is_active'];

    public function __construct(private readonly WarehouseAccessService $access) {}

    public function key(): string
    {
        return 'locations';
    }

    public function fields(): array
    {
        return [
            new Field('code', required: true, aliases: ['location_code', 'bin_code', 'location']),
            new Field('name', required: true, aliases: ['location_name', 'label']),
            new Field('warehouse_code', aliases: ['warehouse']),
            new Field('description', max: 2000),
            new Field('aisle'),
            new Field('shelf', aliases: ['rack']),
            new Field('bin'),
            new Field('capacity', Field::INTEGER, min: 0),
            new Field('is_active', Field::BOOLEAN, aliases: ['active', 'status', 'enabled']),
        ];
    }

    public function mappingRules(): array
    {
        return [['code']];
    }

    public function canImport(User $user): bool
    {
        return $user->hasPermission('manage_locations');
    }

    public function canExport(User $user): bool
    {
        return $user->hasPermission('manage_locations');
    }

    public function plan(array $values, int $line, ImportContext $context): RowPlan
    {
        $plan = new RowPlan;
        $this->parseAll($values, $plan);

        $code = $plan->data['code'] ?? null;
        if ($code === null) {
            return $this->hasErrorFor($plan, 'code') ? $plan : $plan->error('code', 'Every location needs a code.');
        }

        if (($first = $context->seen('code:'.$code, $line)) !== null) {
            return $plan->error('code', "The same location is already on line {$first}.");
        }

        $warehouseId = null;
        if (array_key_exists('warehouse_code', $plan->data)) {
            $warehouseId = $this->warehouseId($plan->data['warehouse_code'], $context);
            if ($warehouseId === null) {
                return $plan->error('warehouse_code', "No warehouse has the code \"{$plan->data['warehouse_code']}\".");
            }
        }

        $matches = ProductLocation::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $context->organizationId)
            ->where('code', $code)
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            return $plan->error('code', 'More than one location has this code. Give each location its own code first.');
        }

        if ($plan->failed()) {
            return $plan;
        }

        $attributes = $plan->data;
        unset($attributes['warehouse_code']);
        if ($warehouseId !== null) {
            $attributes['warehouse_id'] = $warehouseId;
        }

        $existing = $matches->first();

        if ($existing === null) {
            if ($context->mode() === 'update_only') {
                return $plan->error('code', 'No location has this code, and the import only updates.');
            }
            if (! $this->access->canAccessWarehouse($context->user, $warehouseId)) {
                return $plan->error('warehouse_code', 'You do not have access to this warehouse.');
            }
            $this->requireForCreate($plan);
            $plan->data = $attributes;
            $plan->action = RowPlan::CREATE;

            return $plan;
        }

        if ($context->mode() === 'create_only') {
            return $plan;
        }

        if (! $this->access->canAccessWarehouse($context->user, $existing->warehouse_id === null ? null : (int) $existing->warehouse_id)) {
            return $plan->error('code', 'This location is in a warehouse you do not have access to.');
        }
        if ($warehouseId !== null && ! $this->access->canAccessWarehouse($context->user, $warehouseId)) {
            return $plan->error('warehouse_code', 'You do not have access to this warehouse.');
        }

        $plan->target = $existing;
        $plan->action = $this->changes($existing, $attributes) ? RowPlan::UPDATE : RowPlan::UNCHANGED;

        return $plan;
    }

    public function apply(RowPlan $plan, ImportContext $context): string
    {
        if ($plan->action === RowPlan::CREATE) {
            $location = new ProductLocation;
            $location->forceFill(['organization_id' => $context->organizationId]);
            $location->fill($plan->data + ['is_active' => true]);
            $location->save();

            return 'created';
        }

        if ($plan->action === RowPlan::UPDATE) {
            $plan->target->save();

            return 'updated';
        }

        return 'unchanged';
    }

    public function exportHeaders(): array
    {
        return self::COLUMNS;
    }

    public function exportRows(User $user): iterable
    {
        $warehouses = Warehouse::withoutGlobalScopes()
            ->where('organization_id', $user->organization_id)
            ->pluck('code', 'id');

        $query = ProductLocation::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $user->organization_id)
            ->tap(fn ($q) => $this->access->scopeLocations($q, $user))
            ->orderBy('id');

        foreach ($query->lazyById(500) as $location) {
            yield [
                $location->code,
                $location->name,
                $location->warehouse_id === null ? '' : ($warehouses[$location->warehouse_id] ?? ''),
                $location->description,
                $location->aisle,
                $location->shelf,
                $location->bin,
                $location->capacity,
                $location->is_active ? 'yes' : 'no',
            ];
        }
    }

    public function sampleRow(): array
    {
        return ['A-01-03', 'Aisle A, shelf 1, bin 3', 'MAIN', '', 'A', '1', '3', '200', 'yes'];
    }

    private function warehouseId(string $code, ImportContext $context): ?int
    {
        return $context->remember('warehouse:'.mb_strtolower($code), function () use ($code, $context) {
            $id = Warehouse::withoutGlobalScopes()
                ->where('organization_id', $context->organizationId)
                ->whereNull('deleted_at')
                ->whereRaw('lower(code) = ?', [mb_strtolower($code)])
                ->value('id');

            return $id === null ? null : (int) $id;
        });
    }
}
