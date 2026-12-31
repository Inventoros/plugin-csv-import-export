<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Inventory\Supplier;
use Illuminate\Http\UploadedFile;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class XlsxImportTest extends TestCase
{
    private function xlsx(array $rows, ?callable $tweak = null, bool $precalculate = true): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows);
        if ($tweak !== null) {
            $tweak($book->getActiveSheet());
        }
        $path = tempnam(sys_get_temp_dir(), 'cie').'.xlsx';
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas($precalculate);
        $writer->save($path);

        return (string) file_get_contents($path);
    }

    public function test_an_xlsx_file_is_read_by_content_and_imported(): void
    {
        $content = $this->xlsx([
            ['code', 'name', 'lead'],
            ['S1', 'Northwind', 14],
            ['S2', 'Globex', 3.0],
        ], function ($sheet): void {
            // A formula cell: its cached value is used, the formula is never run.
            $sheet->setCellValue('B4', '=CONCAT("Ini","tech")');
            $sheet->setCellValue('A4', 'S3');
        });

        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/imports', [
            'entity' => 'suppliers',
            'file' => UploadedFile::fake()->createWithContent('suppliers.xlsx', $content),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $run = Run::query()->latest('id')->firstOrFail();
        $this->assertSame('xlsx', $run->format);
        $this->assertSame(['code', 'name', 'lead'], $run->headers);

        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/check", ['mapping' => ['code' => '0', 'name' => '1']]);
        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/commit");

        $run->refresh();
        $this->assertSame(Run::STATUS_COMPLETED, $run->status, (string) $run->message);
        $this->assertSame(3, $run->total_rows);

        $names = Supplier::withoutGlobalScopes()->orderBy('code')->pluck('name', 'code')->all();
        $this->assertSame('Northwind', $names['S1']);
        $this->assertSame('Globex', $names['S2']);
        $this->assertSame('Initech', $names['S3'], 'the value Excel cached for the formula, never the formula');
    }

    public function test_a_formula_without_a_cached_value_is_never_calculated(): void
    {
        $content = $this->xlsx([['code', 'name'], ['S1', 'x']], function ($sheet): void {
            $sheet->setCellValue('B2', '=WEBSERVICE("http://127.0.0.1:9/leak")');
        }, false);

        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/imports', [
            'entity' => 'suppliers',
            'file' => UploadedFile::fake()->createWithContent('suppliers.xlsx', $content),
        ])->assertRedirect();
        $run = Run::query()->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/check", ['mapping' => ['code' => '0', 'name' => '1']]);

        $run->refresh();
        $this->assertSame(1, $run->error_count, 'the name is blank, so the new supplier is refused');
        $this->assertSame(0, Supplier::withoutGlobalScopes()->count());
    }

    public function test_tab_separated_supplier_exports_can_be_uploaded_as_tsv(): void
    {
        $this->upload($this->admin, 'suppliers', "code\tname\nV1\tGreen Co\n", 'vendors.tsv')
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(['code' => 0, 'name' => 1], Run::query()->sole()->mapping);
    }

    public function test_a_csv_renamed_to_xlsx_is_still_read_as_csv(): void
    {
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/imports', [
            'entity' => 'suppliers',
            'file' => UploadedFile::fake()->createWithContent('renamed.xlsx',"code,name\nS1,Northwind\n"),
        ])->assertRedirect();

        $this->assertSame('csv', Run::query()->latest('id')->firstOrFail()->format);
    }
}
