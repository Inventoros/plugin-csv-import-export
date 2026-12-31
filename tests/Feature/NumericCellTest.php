<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Customer;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class NumericCellTest extends TestCase
{
    public function test_malformed_grouping_does_not_multiply_an_amount_or_count(): void
    {
        $customers = $this->import($this->admin, 'customers', $this->csv([
            ['code', 'name', 'credit_limit'],
            ['A', 'Valid', '$1,234.50'],
            ['B', 'Decimal comma', '4,25'],
            ['C', 'Mixed separators', '1.234,56'],
        ]));
        $this->assertSame([1, 2], [$customers->created_count, $customers->error_count]);
        $this->assertSame(1234.50, (float) Customer::withoutGlobalScopes()->where('code', 'A')->value('credit_limit'));

        $locations = $this->import($this->admin, 'locations', $this->csv([
            ['code', 'name', 'capacity'],
            ['A', 'Valid', '1 234'],
            ['B', 'Decimal comma', '1,5'],
            ['C', 'Invalid spacing', '1 2'],
        ]));
        $this->assertSame([1, 2], [$locations->created_count, $locations->error_count]);
    }
}
