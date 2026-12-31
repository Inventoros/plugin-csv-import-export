<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Inventory\SupplierPriceHistory;
use Database\Factories\SupplierFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class PriceListsImportTest extends TestCase
{
    public function test_links_are_created_and_updated_through_the_core_product_service(): void
    {
        $widget = $this->product('WIDGET');
        $northwind = SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'NW', 'name' => 'Northwind']);
        $globex = SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'GX', 'name' => 'Globex']);

        // An existing primary link the import must keep.
        DB::table('product_supplier')->insert([
            'product_id' => $widget->id, 'supplier_id' => $globex->id, 'cost_price' => '5.00',
            'supplier_sku' => 'G-1', 'is_primary' => true, 'created_at' => now(), 'updated_at' => now(),
            // Cores that keep the currency of each cost always store it, and
            // a cost gaining one would count as a price change.
            ...(Schema::hasColumn('product_supplier', 'cost_currency') ? ['cost_currency' => $globex->currency] : []),
        ]);

        $run = $this->import($this->admin, 'price_lists', $this->csv([
            ['sku', 'supplier_code', 'supplier_sku', 'cost_price', 'lead_time_days', 'minimum_order_quantity', 'is_primary'],
            ['WIDGET', 'NW', 'NW-88', '4.25', '14', '50', ''],
            ['WIDGET', 'GX', '', '5.50', '', '', ''],
            ['NOPE', 'NW', '', '1', '', '', ''],
            ['WIDGET', 'ZZ', '', '1', '', '', ''],
        ]));

        $this->assertSame([1, 1, 2], [$run->created_count, $run->updated_count, $run->error_count]);

        $links = DB::table('product_supplier')->where('product_id', $widget->id)->get()->keyBy('supplier_id');
        $this->assertCount(2, $links);
        $this->assertSame('4.25', number_format((float) $links[$northwind->id]->cost_price, 2));
        $this->assertSame('NW-88', $links[$northwind->id]->supplier_sku);
        $this->assertSame(14, (int) $links[$northwind->id]->lead_time_days);
        $this->assertSame('5.50', number_format((float) $links[$globex->id]->cost_price, 2));
        $this->assertSame('G-1', $links[$globex->id]->supplier_sku, 'blank cells keep the stored value');
        $this->assertTrue((bool) $links[$globex->id]->is_primary, 'the primary supplier stays primary');
        $this->assertFalse((bool) $links[$northwind->id]->is_primary);

        // The core records price history for every changed cost.
        $this->assertSame(2, SupplierPriceHistory::withoutGlobalScopes()->where('product_id', $widget->id)->count());
    }

    public function test_a_cost_can_be_imported_and_repriced_in_a_different_currency(): void
    {
        if (! Schema::hasColumn('product_supplier', 'cost_currency')) {
            $this->markTestSkipped('The core does not store cost currencies.');
        }
        $widget = $this->product('WIDGET');
        SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'NW', 'currency' => 'USD']);
        $headers = ['sku', 'supplier_code', 'cost_price', 'cost_currency'];
        $this->import($this->admin, 'price_lists', $this->csv([$headers, ['WIDGET', 'NW', '4.25', 'cad']]));
        $links = DB::table('product_supplier')->where('product_id', $widget->id);
        $this->assertSame('CAD', $links->value('cost_currency'));

        $change = $this->import($this->admin, 'price_lists', $this->csv([$headers, ['WIDGET', 'NW', '', 'EUR']]));
        $this->assertSame(1, $change->updated_count);
        $this->assertSame('EUR', $links->value('cost_currency'));
        $this->assertSame(4.25, (float) $links->value('cost_price'));
        $this->assertSame(2, SupplierPriceHistory::withoutGlobalScopes()->where('product_id', $widget->id)->count());
    }

    public function test_the_supplier_price_limit_is_checked_before_writing(): void
    {
        $this->product('WIDGET');
        SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'NW']);
        $run = $this->import($this->admin, 'price_lists', $this->csv([
            ['sku', 'supplier_code', 'cost_price'],
            ['WIDGET', 'NW', '100000000.00'],
        ]));

        $this->assertSame(1, $run->error_count);
        $this->assertSame(0, DB::table('product_supplier')->count());
    }

    public function test_price_lists_observe_the_product_forms_lead_time_and_minimum_order_limits(): void
    {
        $this->product('WIDGET');
        foreach (['A', 'B', 'C'] as $code) {
            SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => $code]);
        }

        $run = $this->import($this->admin, 'price_lists', $this->csv([
            ['sku', 'supplier_code', 'lead_time_days', 'minimum_order_quantity'],
            ['WIDGET', 'A', '3650', '1000000'],
            ['WIDGET', 'B', '3651', '1'],
            ['WIDGET', 'C', '1', '1000001'],
        ]));
        $this->assertSame([1, 2], [$run->created_count, $run->error_count]);
    }

    public function test_a_row_can_make_a_supplier_the_primary_one(): void
    {
        $widget = $this->product('WIDGET');
        $northwind = SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'NW']);
        $globex = SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'GX']);
        DB::table('product_supplier')->insert([
            'product_id' => $widget->id, 'supplier_id' => $globex->id, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->import($this->admin, 'price_lists', $this->csv([['sku', 'supplier_code', 'is_primary'], ['WIDGET', 'NW', 'yes']]));

        $this->assertSame($northwind->id, (int) DB::table('product_supplier')->where('product_id', $widget->id)->where('is_primary', true)->value('supplier_id'));
        $this->assertSame(1, DB::table('product_supplier')->where('product_id', $widget->id)->where('is_primary', true)->count());
    }

    public function test_suppliers_of_another_organization_are_never_linked(): void
    {
        $this->product('WIDGET');
        $other = $this->makeOrganization('Globex');
        SupplierFactory::new()->create(['organization_id' => $other->id, 'code' => 'THEIRS']);

        $run = $this->import($this->admin, 'price_lists', $this->csv([['sku', 'supplier_code', 'cost_price'], ['WIDGET', 'THEIRS', '1']]));

        $this->assertSame(1, $run->error_count);
        $this->assertSame(0, DB::table('product_supplier')->count());
    }
}
