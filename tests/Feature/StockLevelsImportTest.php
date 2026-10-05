<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAdjustmentRequest;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\RunError;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

/**
 * Stock levels never bypass core: every change is a stock adjustment made by
 * the core ApprovalService, with the importer as its author, the location
 * bin and the product total moving together.
 */
final class StockLevelsImportTest extends TestCase
{
    private function bin(Product $product, int $locationId): int
    {
        return (int) ProductLocationStock::query()->where('product_id', $product->id)->where('location_id', $locationId)->value('quantity');
    }

    public function test_counted_quantities_become_recount_adjustments_in_the_ledger(): void
    {
        $main = $this->warehouse('MAIN');
        $a1 = $this->location('A-1', $main);
        $a2 = $this->location('A-2', $main);
        $widget = $this->product('WIDGET', 50, $a1);

        $run = $this->import($this->admin, 'stock_levels', $this->csv([
            ['sku', 'location_code', 'quantity'],
            ['WIDGET', 'A-1', '42'],
            ['WIDGET', 'A-2', '10'],
        ]));

        $this->assertSame(Run::STATUS_COMPLETED, $run->status, (string) $run->message);
        $this->assertSame(2, $run->updated_count);

        $widget->refresh();
        $this->assertSame(52, $widget->stock, 'total = 42 at A-1 + 10 at A-2');
        $this->assertSame(42, $this->bin($widget, $a1->id));
        $this->assertSame(10, $this->bin($widget, $a2->id));

        $adjustments = StockAdjustment::query()->where('product_id', $widget->id)->orderBy('id')->get();
        $this->assertCount(2, $adjustments);
        $this->assertSame([-8, 10], $adjustments->pluck('adjustment_quantity')->all());
        $this->assertSame(['recount', 'recount'], $adjustments->pluck('type')->all());
        $this->assertSame([$this->admin->id, $this->admin->id], $adjustments->pluck('user_id')->all());
        $this->assertSame([$a1->id, $a2->id], $adjustments->pluck('location_id')->all());
        $this->assertSame('CSV import #'.$run->id, $adjustments->first()->reason);
    }

    public function test_reimporting_the_same_counts_changes_nothing(): void
    {
        $a1 = $this->location('A-1');
        $widget = $this->product('WIDGET', 50, $a1);
        $file = $this->csv([['sku', 'location_code', 'quantity'], ['WIDGET', 'A-1', '30']]);

        $this->import($this->admin, 'stock_levels', $file);
        $second = $this->import($this->admin, 'stock_levels', $file);

        $this->assertSame(1, $second->unchanged_count);
        $this->assertSame(0, $second->updated_count);
        $this->assertSame(30, $widget->fresh()->stock);
        $this->assertSame(1, StockAdjustment::query()->where('product_id', $widget->id)->count());
    }

    public function test_adjust_mode_adds_and_removes_and_never_goes_below_zero(): void
    {
        $a1 = $this->location('A-1');
        $widget = $this->product('WIDGET', 5, $a1);
        $gadget = $this->product('GADGET', 2, $a1);

        $run = $this->import($this->admin, 'stock_levels', $this->csv([
            ['sku', 'location_code', 'quantity'],
            ['WIDGET', 'A-1', '+3'],
            ['GADGET', 'A-1', '-5'],
        ]), ['stock_mode' => 'adjust']);

        $this->assertSame(1, $run->updated_count);
        $this->assertSame(1, $run->error_count);
        $this->assertSame(8, $widget->fresh()->stock);
        $this->assertSame(2, $gadget->fresh()->stock);
        $this->assertSame('manual', StockAdjustment::query()->where('product_id', $widget->id)->value('type'));
    }

    public function test_a_negative_count_is_refused_in_set_mode(): void
    {
        $this->product('WIDGET', 5);

        $run = $this->uploadAndCheck($this->admin, 'stock_levels', $this->csv([['sku', 'quantity'], ['WIDGET', '-1']]));

        $this->assertSame(1, $run->error_count);
    }

    public function test_adjustments_are_held_when_the_organization_requires_approval(): void
    {
        $this->organization->forceFill(['settings' => ['approvals' => ['stock_adjustments_enabled' => true]]])->save();
        $a1 = $this->location('A-1');
        $widget = $this->product('WIDGET', 50, $a1);

        $run = $this->import($this->admin, 'stock_levels', $this->csv([['sku', 'location_code', 'quantity'], ['WIDGET', 'A-1', '20']]));

        $this->assertSame(1, $run->held_count);
        $this->assertSame(50, $widget->fresh()->stock, 'stock only moves once approved');
        $this->assertSame(0, StockAdjustment::query()->where('product_id', $widget->id)->count());

        $request = StockAdjustmentRequest::query()->where('product_id', $widget->id)->firstOrFail();
        $this->assertSame(-30, (int) $request->quantity);
        $this->assertSame($a1->id, (int) $request->location_id);
        $this->assertSame(StockAdjustmentRequest::STATUS_PENDING, $request->status);
    }

    public function test_the_import_uses_stock_as_it_is_when_the_row_is_applied(): void
    {
        $a1 = $this->location('A-1');
        $widget = $this->product('WIDGET', 50, $a1);

        $run = $this->uploadAndCheck($this->admin, 'stock_levels', $this->csv([['sku', 'location_code', 'quantity'], ['WIDGET', 'A-1', '40']]));
        $this->assertSame(1, $run->updated_count, 'the dry run planned -10');

        // A sale between the check and the import.
        StockAdjustment::adjust($widget, -5, 'sale', locationId: $a1->id);

        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/commit");

        $this->assertSame(40, $widget->fresh()->stock, 'the count wins, measured against current stock');
        $this->assertSame(-5, (int) StockAdjustment::query()->where('product_id', $widget->id)->where('type', 'recount')->value('adjustment_quantity'));
    }

    public function test_warehouse_access_is_enforced_per_row(): void
    {
        $mine = $this->warehouse('MINE');
        $theirs = $this->warehouse('THEIRS');
        $a1 = $this->location('A-1', $mine);
        $b1 = $this->location('B-1', $theirs);
        $widget = $this->product('WIDGET', 0, $a1);
        $gadget = $this->product('GADGET', 0, $b1);

        $this->grantToMembers(Permissions::IMPORT);
        $this->grantToMembers('manage_stock');
        $this->restrictTo($this->member, $mine);

        $run = $this->import($this->member, 'stock_levels', $this->csv([
            ['sku', 'location_code', 'quantity'],
            ['WIDGET', 'A-1', '5'],
            ['GADGET', 'B-1', '5'],
            ['WIDGET', '', '9'],
        ]));

        $this->assertSame(1, $run->updated_count);
        $this->assertSame(2, $run->error_count);
        $this->assertSame(5, $widget->fresh()->stock);
        $this->assertSame(0, $gadget->fresh()->stock);
    }

    public function test_tracked_products_and_unknown_items_are_refused(): void
    {
        $a1 = $this->location('A-1');
        $this->product('LOT-1', 5, $a1, ['tracking_type' => 'batch']);

        $run = $this->uploadAndCheck($this->admin, 'stock_levels', $this->csv([
            ['sku', 'location_code', 'quantity'],
            ['LOT-1', 'A-1', '3'],
            ['NOPE', 'A-1', '3'],
            ['LOT-1', 'NOWHERE', '3'],
        ]));

        $this->assertSame(3, $run->error_count);
        $messages = RunError::query()->where('run_id', $run->id)->pluck('message')->implode(' | ');
        $this->assertStringContainsString('tracked by batch', $messages);
        $this->assertStringContainsString('No product or variant', $messages);
    }

    public function test_variant_rows_adjust_the_variant_and_refuse_a_location(): void
    {
        $a1 = $this->location('A-1');
        $shirt = $this->product('SHIRT', 0, null, ['has_variants' => true]);
        $variant = ProductVariant::query()->create([
            'product_id' => $shirt->id,
            'organization_id' => $this->organization->id,
            'sku' => 'SHIRT-M',
            'title' => 'Medium',
            'option_values' => ['Size' => 'M'],
            'stock' => 4,
        ]);

        $run = $this->import($this->admin, 'stock_levels', $this->csv([
            ['sku', 'location_code', 'quantity'],
            ['SHIRT-M', '', '9'],
            ['SHIRT', '', '9'],
        ]));

        $this->assertSame(1, $run->updated_count);
        $this->assertSame(1, $run->error_count);
        $this->assertSame(9, (int) $variant->fresh()->stock);

        $run = $this->uploadAndCheck($this->admin, 'stock_levels', $this->csv([['sku', 'location_code', 'quantity'], ['SHIRT-M', 'A-1', '1']]));
        $this->assertSame(1, $run->error_count);
    }

    public function test_a_member_needs_manage_stock_as_well_as_the_plugin_permission(): void
    {
        $this->grantToMembers(Permissions::IMPORT);
        $this->product('WIDGET', 5);

        $this->upload($this->member, 'stock_levels', $this->csv([['sku', 'quantity'], ['WIDGET', '1']]))->assertForbidden();

        $this->grantToMembers('manage_stock');
        $this->upload($this->member, 'stock_levels', $this->csv([['sku', 'quantity'], ['WIDGET', '1']]))->assertRedirect();
    }
}
