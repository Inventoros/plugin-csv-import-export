<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Services\ProductService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier price lists: the link between a product and a supplier, with the
 * supplier's SKU, cost, lead time, minimum order quantity and whether it is
 * the product's primary supplier.
 *
 * Rows go through the core ProductService::syncSuppliers(), the same code
 * the product form uses, so a changed cost is recorded in the supplier price
 * history and the one-primary-supplier rule holds. The product's other
 * supplier links are kept.
 *
 * Needs Edit Products to import; View Products and View Suppliers to export.
 */
final class PriceListsEntity extends Entity
{
    private const COLUMNS = ['sku', 'supplier_code', 'supplier_name', 'supplier_sku', 'cost_price', 'lead_time_days', 'minimum_order_quantity', 'is_primary'];

    private const LINK_FIELDS = ['supplier_sku', 'cost_price', 'lead_time_days', 'minimum_order_quantity', 'cost_currency'];

    private ?bool $hasCostCurrency = null;

    private function hasCostCurrency(): bool
    {
        // Older cores only know the supplier's currency. Check once per
        // entity, never once per row of a long-running import.
        return $this->hasCostCurrency ??= Schema::hasColumn('product_supplier', 'cost_currency');
    }

    public function __construct(private readonly ProductService $products) {}

    public function key(): string
    {
        return 'price_lists';
    }

    public function fields(): array
    {
        return [
            new Field('sku', required: true, aliases: ['product_sku', 'item', 'item_code', 'product']),
            new Field('supplier_code', aliases: ['vendor_code']),
            new Field('supplier_name', aliases: ['supplier', 'vendor', 'vendor_name']),
            new Field('supplier_sku', aliases: ['vendor_sku', 'supplier_part_number', 'mpn', 'part_number']),
            new Field('cost_price', Field::DECIMAL, min: 0, aliases: ['cost', 'price', 'unit_cost', 'purchase_price'], maxAmount: 99999999.99),
            new Field('lead_time_days', Field::INTEGER, min: 0, aliases: ['lead_time', 'lead_days']),
            new Field('minimum_order_quantity', Field::INTEGER, min: 1, aliases: ['moq', 'min_order_qty', 'minimum_order']),
            new Field('is_primary', Field::BOOLEAN, aliases: ['primary', 'preferred', 'primary_supplier']),
            ...($this->hasCostCurrency() ? [new Field('cost_currency', Field::CURRENCY, aliases: ['price_currency', 'unit_cost_currency'])] : []),
        ];
    }

    public function options(): array
    {
        return ['mode' => ['create_update', 'create_only', 'update_only']];
    }

    public function mappingRules(): array
    {
        return [['sku'], ['supplier_code', 'supplier_name']];
    }

    public function canImport(User $user): bool
    {
        return $user->hasPermission('edit_products');
    }

    public function canExport(User $user): bool
    {
        return $user->hasAllPermissions(['view_products', 'view_suppliers']);
    }

    public function plan(array $values, int $line, ImportContext $context): RowPlan
    {
        $plan = new RowPlan;
        $this->parseAll($values, $plan);

        // Match the limits in the product form on manual supplier links.
        foreach (['lead_time_days' => 3650, 'minimum_order_quantity' => 1000000] as $field => $limit) {
            if (($plan->data[$field] ?? 0) > $limit) {
                $plan->error($field, "Must be at most {$limit}.");
            }
        }

        if (! array_key_exists('sku', $plan->data) && ! $this->hasErrorFor($plan, 'sku')) {
            $plan->error('sku', 'Required.');
        }
        if (! array_key_exists('supplier_code', $plan->data) && ! array_key_exists('supplier_name', $plan->data)) {
            $plan->error('supplier_code', 'Give the supplier code or name.');
        }
        if ($plan->failed()) {
            return $plan;
        }

        $product = Product::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $context->organizationId)
            ->where('sku', $plan->data['sku'])
            ->first();
        if ($product === null) {
            return $plan->error('sku', 'No product has this SKU.');
        }

        $supplier = $this->resolveSupplier($plan->data['supplier_code'] ?? null, $plan->data['supplier_name'] ?? null, $context);
        if ($supplier === null) {
            return $plan->error(array_key_exists('supplier_code', $plan->data) ? 'supplier_code' : 'supplier_name', 'No supplier matches.');
        }

        if (($first = $context->seen($product->id.'@'.$supplier->id, $line)) !== null) {
            return $plan->error('sku', "The same product and supplier are already on line {$first}.");
        }

        $link = DB::table('product_supplier')
            ->where('product_id', $product->id)
            ->where('supplier_id', $supplier->id)
            ->first();

        $plan->extra = ['product' => $product, 'supplier' => $supplier];

        if ($link === null) {
            if ($context->mode() === 'update_only') {
                return $plan->error('supplier_code', 'This product is not linked to this supplier yet, and the import only updates.');
            }
            $plan->action = RowPlan::CREATE;

            return $plan;
        }

        if ($context->mode() === 'create_only') {
            return $plan;
        }

        $changed = false;
        foreach (self::LINK_FIELDS as $field) {
            if (array_key_exists($field, $plan->data) && (string) $plan->data[$field] !== $this->stored($link->{$field}, $field)) {
                $changed = true;
            }
        }
        if (($plan->data['is_primary'] ?? null) === true && ! (bool) $link->is_primary) {
            $changed = true;
        }

        $plan->action = $changed ? RowPlan::UPDATE : RowPlan::UNCHANGED;

        return $plan;
    }

    public function apply(RowPlan $plan, ImportContext $context): string
    {
        if ($plan->action === RowPlan::UNCHANGED) {
            return 'unchanged';
        }

        /** @var Product $product */
        $product = Product::withoutGlobalScopes()->whereKey($plan->extra['product']->id)->lockForUpdate()->firstOrFail();
        $supplierId = (int) $plan->extra['supplier']->id;

        $rows = DB::table('product_supplier')
            ->where('product_id', $product->id)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->map(fn ($link) => [
                'supplier_id' => (int) $link->supplier_id,
                'supplier_sku' => $link->supplier_sku,
                'cost_price' => $link->cost_price,
                'lead_time_days' => $link->lead_time_days,
                'minimum_order_quantity' => $link->minimum_order_quantity,
                'is_primary' => (bool) $link->is_primary,
            ])
            ->keyBy('supplier_id')
            ->all();

        $existed = isset($rows[$supplierId]);
        $row = $rows[$supplierId] ?? ['supplier_id' => $supplierId, 'is_primary' => false];
        foreach (self::LINK_FIELDS as $field) {
            if (array_key_exists($field, $plan->data)) {
                $row[$field] = $plan->data[$field];
            }
        }

        if (($plan->data['is_primary'] ?? null) === true) {
            foreach ($rows as $id => $other) {
                $rows[$id]['is_primary'] = false;
            }
            $row['is_primary'] = true;
        }

        $rows[$supplierId] = $row;

        // syncSuppliers makes the first row flagged primary the primary (or
        // the first row when none is): primary first keeps it stable.
        uasort($rows, fn ($a, $b) => ($b['is_primary'] ? 1 : 0) <=> ($a['is_primary'] ? 1 : 0));

        $this->products->syncSuppliers($product, array_values($rows));

        return $existed ? 'updated' : 'created';
    }

    public function exportHeaders(): array
    {
        return $this->hasCostCurrency() ? [...self::COLUMNS, 'cost_currency'] : self::COLUMNS;
    }

    public function exportRows(User $user): iterable
    {
        $query = DB::table('product_supplier')
            ->join('products', 'products.id', '=', 'product_supplier.product_id')
            ->join('suppliers', 'suppliers.id', '=', 'product_supplier.supplier_id')
            ->where('products.organization_id', $user->organization_id)
            ->where('suppliers.organization_id', $user->organization_id)
            ->whereNull('products.deleted_at')
            ->whereNull('suppliers.deleted_at')
            ->select([
                'product_supplier.id', 'products.sku', 'suppliers.code', 'suppliers.name',
                'product_supplier.supplier_sku', 'product_supplier.cost_price', 'product_supplier.lead_time_days',
                'product_supplier.minimum_order_quantity', 'product_supplier.is_primary',
                ...($this->hasCostCurrency() ? ['product_supplier.cost_currency'] : []),
            ])
            ->orderBy('product_supplier.id');

        foreach ($query->lazyById(500, 'product_supplier.id', 'id') as $link) {
            yield [
                $link->sku,
                $link->code,
                $link->name,
                $link->supplier_sku,
                $link->cost_price === null ? '' : number_format((float) $link->cost_price, 2, '.', ''),
                $link->lead_time_days,
                $link->minimum_order_quantity,
                $link->is_primary ? 'yes' : 'no',
                ...($this->hasCostCurrency() ? [$link->cost_currency] : []),
            ];
        }
    }

    public function sampleRow(): array
    {
        return ['WIDGET-001', 'SUP-001', 'Northwind Traders', 'NW-88812', '4.25', '14', '50', 'yes', ...($this->hasCostCurrency() ? ['USD'] : [])];
    }

    private function stored(mixed $value, string $field): string
    {
        if ($value === null) {
            return '';
        }

        return $field === 'cost_price' ? number_format((float) $value, 2, '.', '') : (string) $value;
    }

    private function resolveSupplier(?string $code, ?string $name, ImportContext $context): ?Supplier
    {
        $key = 'supplier:'.mb_strtolower((string) $code).'|'.mb_strtolower((string) $name);

        return $context->remember($key, function () use ($code, $name, $context) {
            $query = Supplier::withoutGlobalScope(OrganizationScope::class)->where('organization_id', $context->organizationId);

            if ($code !== null) {
                return (clone $query)->where('code', $code)->first();
            }

            $matches = (clone $query)->whereRaw('lower(name) = ?', [mb_strtolower((string) $name)])->limit(2)->get();

            return $matches->count() === 1 ? $matches->first() : null;
        });
    }
}
