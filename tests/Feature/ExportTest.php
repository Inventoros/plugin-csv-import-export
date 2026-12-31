<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory\ProductLocationStock;
use Database\Factories\SupplierFactory;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;

final class ExportTest extends TestCase
{
    private function export(string $entity, string $format = 'csv', $user = null): Run
    {
        $this->actingAs($user ?? $this->admin)
            ->post('/p/csv-import-export/actions/exports', ['entity' => $entity, 'format' => $format])
            ->assertRedirect();

        return Run::query()->latest('id')->firstOrFail();
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function rows(Run $run): array
    {
        $content = (string) file_get_contents(Files::absolute((string) $run->file_path));
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        return array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_values(array_filter(preg_split('/\r?\n/', (string) $content))));
    }

    public function test_a_supplier_export_holds_only_the_organizations_rows_with_formulas_neutralised(): void
    {
        SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'S1', 'name' => '=HYPERLINK("https://evil.example","x")', 'notes' => '-5']);
        SupplierFactory::new()->create(['organization_id' => $this->makeOrganization('Other')->id, 'code' => 'THEIRS']);

        $run = $this->export('suppliers');

        $this->assertSame(Run::STATUS_COMPLETED, $run->status, (string) $run->message);
        $this->assertSame(1, $run->total_rows);

        $rows = $this->rows($run);
        $this->assertSame('code', $rows[0][0]);
        $this->assertCount(2, $rows);
        $this->assertSame('S1', $rows[1][0]);
        $this->assertSame('\'=HYPERLINK("https://evil.example","x")', $rows[1][1]);
        $this->assertSame('-5', $rows[1][array_search('notes', $rows[0], true)], 'plain numbers are left alone');
    }

    public function test_an_export_can_be_imported_again_unchanged(): void
    {
        Customer::factory()->count(3)->create(['organization_id' => $this->organization->id]);
        Customer::withoutGlobalScopes()->get()->each(fn ($customer, $i) => $customer->update([
            'code' => 'C-'.$i,
            // Neutralised on the way out, restored on the way back in.
            'phone' => '+1 555 010'.$i,
        ]));

        $run = $this->export('customers');
        $content = (string) file_get_contents(Files::absolute((string) $run->file_path));

        $import = $this->import($this->admin, 'customers', $content);

        $this->assertSame(3, $import->unchanged_count);
        $this->assertSame(0, $import->error_count + $import->created_count + $import->updated_count);
    }

    public function test_an_xlsx_export_opens_as_a_spreadsheet_with_typed_cells(): void
    {
        $location = $this->location('A-1');
        $this->product('WIDGET', 7, $location);

        $run = $this->export('stock_levels', 'xlsx');
        $this->assertSame(Run::STATUS_COMPLETED, $run->status, (string) $run->message);

        $sheet = IOFactory::load(Files::absolute((string) $run->file_path))->getActiveSheet();
        $this->assertSame('sku', $sheet->getCell('A1')->getValue());
        $this->assertSame('WIDGET', $sheet->getCell('A2')->getValue());
        $this->assertSame('A-1', $sheet->getCell('C2')->getValue());
        $this->assertSame(7, (int) $sheet->getCell('E2')->getValue());
    }

    public function test_stock_exports_follow_warehouse_access(): void
    {
        $mine = $this->warehouse('MINE');
        $theirs = $this->warehouse('THEIRS');
        $a = $this->location('A-1', $mine);
        $b = $this->location('B-1', $theirs);
        $widget = $this->product('WIDGET', 0);
        ProductLocationStock::query()->create(['organization_id' => $this->organization->id, 'product_id' => $widget->id, 'location_id' => $a->id, 'quantity' => 3]);
        ProductLocationStock::query()->create(['organization_id' => $this->organization->id, 'product_id' => $widget->id, 'location_id' => $b->id, 'quantity' => 9]);
        $widget->forceFill(['stock' => 12])->save();

        $this->grantToMembers(Permissions::EXPORT);
        $this->restrictTo($this->member, $mine);

        $mineOnly = $this->export('stock_levels', 'csv', $this->member);
        $rows = $this->rows($mineOnly);
        $this->assertCount(2, $rows);
        $this->assertSame(['WIDGET', 'A-1', '3'], [$rows[1][0], $rows[1][2], $rows[1][4]]);

        // The admin's full export stays out of the restricted member's reach.
        $full = $this->export('stock_levels');
        $this->assertCount(3, $this->rows($full));
        $this->actingAs($this->member)->get("/p/csv-import-export/files/runs/{$full->id}/export")->assertForbidden();
        $this->actingAs($this->member)->get("/p/csv-import-export/files/runs/{$mineOnly->id}/export")->assertOk();
    }

    public function test_price_list_export_includes_the_link_currency(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('product_supplier', 'cost_currency')) {
            $this->markTestSkipped('The core does not store cost currencies.');
        }
        $widget = $this->product('WIDGET');
        $supplier = SupplierFactory::new()->create(['organization_id' => $this->organization->id, 'code' => 'NW', 'currency' => 'USD']);
        DB::table('product_supplier')->insert([
            'product_id' => $widget->id, 'supplier_id' => $supplier->id,
            'cost_price' => '6.50', 'cost_currency' => 'CAD', 'is_primary' => true,
        ]);

        [$headers, $row] = $this->rows($this->export('price_lists'));
        $this->assertContains('cost_currency', $headers);
        $this->assertSame('CAD', array_combine($headers, $row)['cost_currency']);
    }

    public function test_price_list_export_needs_view_suppliers(): void
    {
        $this->grantToMembers(Permissions::EXPORT);

        $this->actingAs($this->member)
            ->post('/p/csv-import-export/actions/exports', ['entity' => 'price_lists', 'format' => 'csv'])
            ->assertForbidden();

        $this->grantToMembers('view_suppliers');
        $run = $this->export('price_lists', 'csv', $this->member);
        $this->assertSame(Run::STATUS_COMPLETED, $run->status);
    }

    public function test_downloading_an_export_checks_the_organization_and_names_the_file(): void
    {
        SupplierFactory::new()->create(['organization_id' => $this->organization->id]);
        $run = $this->export('suppliers');

        $response = $this->actingAs($this->admin)->get("/p/csv-import-export/files/runs/{$run->id}/export");
        $response->assertOk();
        $this->assertStringContainsString('inventoros-suppliers-', (string) $response->headers->get('content-disposition'));

        $outsider = $this->makeUser($this->makeOrganization('Other'), 'admin');
        $this->actingAs($outsider)->get("/p/csv-import-export/files/runs/{$run->id}/export")->assertNotFound();
        $this->get("/p/csv-import-export/files/runs/{$run->id}/export");
        $this->assertTrue(true);
    }

    public function test_the_sample_file_has_the_entity_columns(): void
    {
        $response = $this->actingAs($this->admin)->get('/p/csv-import-export/files/samples/locations');

        $response->assertOk();
        $this->assertStringContainsString('code,name,warehouse_code', $response->streamedContent());
        $this->actingAs($this->admin)->get('/p/csv-import-export/files/samples/products')->assertNotFound();
    }

    public function test_the_error_report_lists_rows_with_their_original_cells(): void
    {
        $run = $this->uploadAndCheck($this->admin, 'suppliers', $this->csv([['code', 'name', 'email'], ['S1', '=1+1', 'bad']]));

        $content = $this->actingAs($this->admin)->get("/p/csv-import-export/files/runs/{$run->id}/errors")->streamedContent();

        $this->assertStringContainsString('line,field,problem,code,name,email', $content);
        $this->assertStringContainsString('2,email,', $content);
        $this->assertStringContainsString("'=1+1", $content, 'the original cells are neutralised too');
    }

    public function test_exports_never_leave_files_in_public_storage(): void
    {
        SupplierFactory::new()->create(['organization_id' => $this->organization->id]);
        $run = $this->export('suppliers');

        $this->assertStringStartsWith(Files::ROOT.'/'.$this->organization->id.'/', (string) $run->file_path);
        $this->assertSame(0, DB::table('plg_csv_import_export_runs')->where('file_path', 'like', 'public/%')->count());
    }
}
