<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory\ProductLocation;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class CustomersAndLocationsImportTest extends TestCase
{
    public function test_a_customer_cannot_be_changed_twice_using_email_then_code(): void
    {
        $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'code' => 'A', 'email' => 'a@example.com']);
        $run = $this->import($this->admin, 'customers', $this->csv([
            ['code', 'email', 'phone'],
            ['', 'a@example.com', '555-0001'],
            ['A', '', '555-0002'],
        ]));
        $this->assertSame([1, 1], [$run->updated_count, $run->error_count]);
        $this->assertSame('555-0001', $customer->fresh()->phone);
    }

    public function test_customers_are_matched_by_code_then_email_and_fire_core_hooks(): void
    {
        $created = [];
        add_action('customer_created', function ($customer) use (&$created): void {
            $created[] = $customer->name;
        });

        Customer::factory()->create(['organization_id' => $this->organization->id, 'code' => null, 'email' => 'jane@example.com', 'name' => 'Jane']);

        $run = $this->import($this->admin, 'customers', $this->csv([
            ['code', 'name', 'email', 'credit_limit', 'billing_country'],
            ['', 'Jane Smith', 'JANE@example.com', '1,500.50', 'CA'],
            ['C-2', 'Bob', 'bob@example.com', '', ''],
            ['C-3', 'Bad limit', '', 'lots', ''],
        ]));

        $this->assertSame(Run::STATUS_COMPLETED, $run->status, (string) $run->message);
        $this->assertSame([1, 1, 1], [$run->created_count, $run->updated_count, $run->error_count]);

        $jane = Customer::withoutGlobalScopes()->where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('Jane Smith', $jane->name);
        $this->assertSame('1500.50', (string) $jane->credit_limit);
        $this->assertSame('CA', $jane->billing_country);
        $this->assertContains('Bob', $created);
    }

    public function test_a_member_who_may_only_edit_customers_cannot_create_them(): void
    {
        $this->grantToMembers(Permissions::IMPORT);
        $this->grantToMembers('edit_customers');
        Customer::factory()->create(['organization_id' => $this->organization->id, 'code' => 'C-1', 'name' => 'Old']);

        $run = $this->import($this->member, 'customers', $this->csv([['code', 'name'], ['C-1', 'New'], ['C-2', 'Brand new']]));

        $this->assertSame(1, $run->updated_count);
        $this->assertSame(1, $run->error_count);
        $this->assertFalse(Customer::withoutGlobalScopes()->where('code', 'C-2')->exists());
    }

    public function test_capacity_must_fit_an_integer_column(): void
    {
        $run = $this->import($this->admin, 'locations', $this->csv([
            ['code', 'name', 'capacity'],
            ['A', 'Valid', '2,147,483,647'],
            ['B', 'Too large', '2147483648'],
            ['C', 'Beyond PHP integers', '999999999999999999999'],
        ]));

        $this->assertSame([1, 2], [$run->created_count, $run->error_count]);
    }

    public function test_locations_are_created_in_warehouses_matched_by_code(): void
    {
        $main = $this->warehouse('MAIN');
        $this->location('A-1')->forceFill(['name' => 'Old'])->save();

        $run = $this->import($this->admin, 'locations', $this->csv([
            ['code', 'name', 'warehouse_code', 'aisle', 'shelf', 'bin', 'capacity'],
            ['A-1', 'Aisle A bin 1', 'main', 'A', '1', '1', '100'],
            ['B-2', 'Aisle B bin 2', 'MAIN', 'B', '2', '2', ''],
            ['C-3', 'Nowhere', 'NOPE', '', '', '', ''],
            ['D-4', 'Negative', '', '', '', '', '-4'],
        ]));

        $this->assertSame([1, 1, 2], [$run->created_count, $run->updated_count, $run->error_count]);

        $a1 = ProductLocation::withoutGlobalScopes()->where('code', 'A-1')->firstOrFail();
        $this->assertSame('Aisle A bin 1', $a1->name);
        $this->assertSame($main->id, (int) $a1->warehouse_id);
        $this->assertSame(100, $a1->capacity);
        $this->assertSame($main->id, (int) ProductLocation::withoutGlobalScopes()->where('code', 'B-2')->value('warehouse_id'));
    }

    public function test_a_restricted_user_only_creates_and_changes_locations_in_their_warehouses(): void
    {
        $mine = $this->warehouse('MINE');
        $theirs = $this->warehouse('THEIRS');
        $this->location('T-1', $theirs);

        $this->grantToMembers(Permissions::IMPORT);
        $this->grantToMembers('manage_locations');
        $this->restrictTo($this->member, $mine);

        $run = $this->import($this->member, 'locations', $this->csv([
            ['code', 'name', 'warehouse_code'],
            ['M-1', 'Mine', 'MINE'],
            ['X-1', 'Theirs', 'THEIRS'],
            ['T-1', 'Renamed', ''],
            ['N-1', 'No warehouse', ''],
        ]));

        $this->assertSame(1, $run->created_count);
        $this->assertSame(3, $run->error_count);
        $this->assertSame('Location T-1', ProductLocation::withoutGlobalScopes()->where('code', 'T-1')->value('name'));
    }
}
