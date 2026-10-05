<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustmentRequest;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ApprovalService;
use App\Services\WarehouseAccessService;
use Inventoros\Plugins\CsvImportExport\Support\RowFailed;

/**
 * Stock levels per location, imported as audited stock adjustments.
 *
 * The plugin never writes a quantity directly. Every changed row becomes a
 * stock adjustment through the core ApprovalService, exactly like the Stock
 * Adjustments form: it lands in the adjustment ledger with the importer as
 * its author, moves the location bin and the product total together under a
 * row lock, and is held for approval when the organization's approval rules
 * cover it (the row then counts as "held" and stock changes on approval).
 *
 * Two modes:
 *  - set (default): the file holds counted quantities. The difference from
 *    what is on hand at that location becomes a "recount" adjustment; a row
 *    that already matches changes nothing, so re-importing the same file is
 *    harmless.
 *  - adjust: the file holds signed changes (+5, -2), booked as "manual".
 *
 * A row names a product (or variant) by SKU or barcode, and a location by
 * code. A blank location means the product's total, as in the core form.
 * Variant stock has no locations. Batch- and serial-tracked products are
 * refused: their units must be counted with a stock audit so batches and
 * serials stay right.
 *
 * Needs Manage Stock. Warehouse access applies to every row.
 */
final class StockLevelsEntity extends Entity
{
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly WarehouseAccessService $access,
    ) {}

    public function key(): string
    {
        return 'stock_levels';
    }

    public function fields(): array
    {
        return [
            new Field('sku', required: true, aliases: ['product_sku', 'variant_sku', 'item', 'item_code', 'barcode', 'product']),
            new Field('location_code', aliases: ['location', 'bin', 'bin_code']),
            new Field('quantity', Field::INTEGER, required: true, aliases: ['qty', 'on_hand', 'count', 'counted', 'stock', 'change']),
            new Field('reason', aliases: ['adjustment_reason']),
            new Field('notes', max: 2000, aliases: ['note', 'comment', 'comments']),
        ];
    }

    public function options(): array
    {
        return ['stock_mode' => ['set', 'adjust']];
    }

    public function mappingRules(): array
    {
        return [['sku'], ['quantity']];
    }

    public function canImport(User $user): bool
    {
        return $user->hasPermission('manage_stock');
    }

    public function canExport(User $user): bool
    {
        return $user->hasPermission('view_products');
    }

    private function setMode(ImportContext $context): bool
    {
        return $context->option('stock_mode', 'set') !== 'adjust';
    }

    public function plan(array $values, int $line, ImportContext $context): RowPlan
    {
        $plan = new RowPlan;
        $this->parseAll($values, $plan);

        foreach (['sku', 'quantity'] as $required) {
            if (! array_key_exists($required, $plan->data) && ! $this->hasErrorFor($plan, $required)) {
                $plan->error($required, 'Required.');
            }
        }

        if ($plan->failed()) {
            return $plan;
        }

        $quantity = (int) $plan->data['quantity'];
        if ($this->setMode($context) && $quantity < 0) {
            return $plan->error('quantity', 'A counted quantity cannot be negative.');
        }

        [$product, $variant] = $this->resolveItem((string) $plan->data['sku'], $context);
        if ($product === null) {
            return $plan->error('sku', 'No product or variant has this SKU or barcode.');
        }

        $trackingType = $product->tracking_type?->value ?? 'none';
        if ($trackingType !== 'none') {
            return $plan->error('sku', 'This product is tracked by '.$trackingType.'. Count it with a stock audit so its '.$trackingType.' records stay right.');
        }

        if ($variant === null && $product->has_variants) {
            return $plan->error('sku', 'This product keeps stock per variant. Use the variant SKU.');
        }

        $location = null;
        if (array_key_exists('location_code', $plan->data)) {
            if ($variant !== null) {
                return $plan->error('location_code', 'Variant stock is not tracked by location. Leave the location empty for a variant.');
            }
            $location = $this->resolveLocation((string) $plan->data['location_code'], $context);
            if ($location === null) {
                return $plan->error('location_code', 'No active location has this code.');
            }
        }

        if (! $this->access->canAccessLocation($context->user, $location)) {
            return $plan->error('location_code', $location === null
                ? 'You can only change stock at locations in your warehouses. Add a location code.'
                : 'This location is in a warehouse you do not have access to.');
        }

        $key = ($variant ? 'v'.$variant->id : 'p'.$product->id).'@'.($location?->id ?? '-');
        if (($first = $context->seen($key, $line)) !== null) {
            return $plan->error('sku', "The same item and location are already on line {$first}.");
        }

        $current = $this->onHand($product, $variant, $location?->id);
        $delta = $this->setMode($context) ? $quantity - $current : $quantity;

        if (! $this->setMode($context) && $current + $delta < 0) {
            return $plan->error('quantity', "Cannot remove ".abs($delta)." units; only {$current} on hand there.");
        }

        $plan->extra = ['product' => $product, 'variant' => $variant, 'location' => $location, 'line' => $line];
        $plan->data['current'] = $current;
        $plan->data['delta'] = $delta;
        $plan->action = $delta === 0 ? RowPlan::UNCHANGED : RowPlan::UPDATE;

        return $plan;
    }

    public function apply(RowPlan $plan, ImportContext $context): string
    {
        /** @var Product $product */
        $product = $plan->extra['product'];
        /** @var ProductVariant|null $variant */
        $variant = $plan->extra['variant'];
        /** @var ProductLocation|null $location */
        $location = $plan->extra['location'];

        // Take the same row lock the core adjustment takes, then read the
        // quantity again: a sale between the dry run (or plan()) and now
        // must not be overwritten by a stale difference.
        if ($variant !== null) {
            $variant = ProductVariant::withoutGlobalScopes()->whereKey($variant->id)->lockForUpdate()->firstOrFail();
        } else {
            $product = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        }

        $current = $this->onHand($product, $variant, $location?->id);
        $delta = $this->setMode($context)
            ? (int) $plan->data['quantity'] - $current
            : (int) $plan->data['delta'];

        if ($delta === 0) {
            return 'unchanged';
        }

        if ($current + $delta < 0) {
            throw new RowFailed('quantity', "Cannot remove ".abs($delta)." units; only {$current} on hand there.");
        }

        $result = $this->approvals->submitStockAdjustment(
            user: $context->user,
            product: $product,
            variant: $variant,
            quantity: $delta,
            type: $this->setMode($context) ? 'recount' : 'manual',
            reason: $plan->data['reason'] ?? 'CSV import #'.$context->run->id,
            notes: $plan->data['notes'] ?? ('Imported from '.($context->run->original_name ?? 'a file').', line '.$plan->extra['line'].'.'),
            locationId: $location?->id,
        );

        return $result instanceof StockAdjustmentRequest ? 'held' : 'updated';
    }

    public function exportHeaders(): array
    {
        return ['sku', 'product_name', 'location_code', 'warehouse_code', 'quantity'];
    }

    public function exportRows(User $user): iterable
    {
        $organizationId = (int) $user->organization_id;
        $restricted = $this->access->isRestricted($user);

        $locations = ProductLocation::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->get(['id', 'code', 'warehouse_id'])
            ->keyBy('id');
        $warehouses = Warehouse::withoutGlobalScopes()->where('organization_id', $organizationId)->pluck('code', 'id');

        $products = Product::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->orderBy('id');

        foreach ($products->lazyById(500) as $product) {
            if ($product->has_variants) {
                if ($restricted) {
                    continue;
                }
                $variants = ProductVariant::withoutGlobalScopes()->where('product_id', $product->id)->orderBy('id')->get();
                foreach ($variants as $variant) {
                    yield [$variant->sku, $product->name.' - '.$variant->title, '', '', (int) $variant->stock];
                }

                continue;
            }

            $bins = ProductLocationStock::query()
                ->where('product_id', $product->id)
                ->tap(fn ($q) => $this->access->scopeByLocation($q, $user, 'location_id'))
                ->orderBy('location_id')
                ->get();

            if ($bins->isEmpty()) {
                if ($restricted) {
                    continue;
                }
                $locationId = $product->location_id;
                $location = $locationId === null ? null : $locations->get($locationId);
                yield [
                    $product->sku,
                    $product->name,
                    $location?->code ?? '',
                    $location?->warehouse_id === null ? '' : ($warehouses[$location->warehouse_id] ?? ''),
                    (int) $product->stock,
                ];

                continue;
            }

            foreach ($bins as $bin) {
                $location = $locations->get($bin->location_id);
                yield [
                    $product->sku,
                    $product->name,
                    $location?->code ?? '',
                    $location?->warehouse_id === null ? '' : ($warehouses[$location->warehouse_id] ?? ''),
                    (int) $bin->quantity,
                ];
            }
        }
    }

    public function sampleRow(): array
    {
        return ['WIDGET-001', 'Blue widget', 'A-01-03', 'MAIN', '24'];
    }

    /**
     * What is on hand for the row: the variant's stock, the product total
     * (no location), or the product at one location. A product that has
     * never been binned holds its whole stock at its assigned location, which
     * is how the core seeds the bin on its first location adjustment.
     */
    private function onHand(Product $product, ?ProductVariant $variant, ?int $locationId): int
    {
        if ($variant !== null) {
            return (int) $variant->stock;
        }

        if ($locationId === null) {
            return (int) $product->stock;
        }

        $binned = ProductLocationStock::query()->where('product_id', $product->id)->exists();
        if (! $binned) {
            return (int) $product->location_id === $locationId ? (int) $product->stock : 0;
        }

        return (int) (ProductLocationStock::query()
            ->where('product_id', $product->id)
            ->where('location_id', $locationId)
            ->value('quantity') ?? 0);
    }

    /**
     * @return array{0: Product|null, 1: ProductVariant|null}
     */
    private function resolveItem(string $code, ImportContext $context): array
    {
        $products = Product::withoutGlobalScope(OrganizationScope::class)->where('organization_id', $context->organizationId);
        $variants = ProductVariant::withoutGlobalScopes()->where('organization_id', $context->organizationId)->whereNull('deleted_at');

        foreach (['sku', 'barcode'] as $column) {
            $product = (clone $products)->where($column, $code)->first();
            if ($product !== null) {
                return [$product, null];
            }

            $variant = (clone $variants)->where($column, $code)->first();
            if ($variant !== null) {
                $parent = (clone $products)->whereKey($variant->product_id)->first();

                return $parent === null ? [null, null] : [$parent, $variant];
            }
        }

        return [null, null];
    }

    private function resolveLocation(string $code, ImportContext $context): ?ProductLocation
    {
        return $context->remember('location:'.mb_strtolower($code), fn () => ProductLocation::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $context->organizationId)
            ->where('is_active', true)
            ->whereRaw('lower(code) = ?', [mb_strtolower($code)])
            ->orderBy('id')
            ->first());
    }
}
