<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Services\PluginService;
use App\Support\PluginPageRoutes;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\CsvImportExport\CsvImportExportPlugin;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\Migrations;
use Tests\TestCase as InventorosTestCase;

/**
 * Boots Inventoros with the plugin activated through the real lifecycle.
 *
 * At runtime an active plugin is loaded while the application boots, before
 * routes/web.php adds plugin pages. In a test the database (and so the
 * plugins table) only exists after boot, so the plugin is activated here and
 * its pages and console commands are added the way boot would have added
 * them.
 */
abstract class TestCase extends InventorosTestCase
{
    use RefreshDatabase {
        migrateDatabases as migrateCoreDatabases;
    }

    protected Organization $organization;

    protected User $admin;

    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        // Uploads, working copies and exports go to a throwaway disk.
        Storage::fake('local');

        $this->activatePlugin();

        $this->organization = $this->makeOrganization('Acme');
        $this->admin = $this->makeUser($this->organization, 'admin');
        $this->member = $this->makeUser($this->organization, 'member');

        Role::firstOrCreate(['slug' => 'system-member'], [
            'name' => 'Member', 'is_system' => true, 'permissions' => ['view_products'],
        ]);
    }

    /**
     * Create the plugin's tables right after the core schema, before
     * RefreshDatabase opens its per-test transaction. MySQL commits DDL
     * implicitly, so creating them inside the transaction would end it.
     */
    protected function migrateDatabases(): void
    {
        $this->migrateCoreDatabases();
        Migrations::run();
    }

    /**
     * A test that drops the plugin's tables (uninstall) commits that DDL on
     * MySQL; make the next test migrate again from scratch.
     */
    protected function forgetMigratedState(): void
    {
        RefreshDatabaseState::$migrated = false;
    }

    protected function activatePlugin(): void
    {
        app(PluginService::class)->activatePlugin(CsvImportExportPlugin::SLUG);

        PluginPageRoutes::register();
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        $kernel = $this->app->make(Kernel::class);
        foreach (CsvImportExportPlugin::commands() as $command) {
            $kernel->registerCommand($this->app->make($command));
        }
    }

    protected function makeOrganization(string $name): Organization
    {
        // Unique per process: on MySQL a test that runs DDL (uninstall)
        // commits its rows, so names and emails must not repeat.
        $suffix = bin2hex(random_bytes(4));

        return Organization::create([
            'name' => $name,
            'email' => strtolower($name).'-'.$suffix.'@example.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);
    }

    protected function makeUser(Organization $organization, string $role): User
    {
        $n = bin2hex(random_bytes(4));

        return User::create([
            'name' => ucfirst($role).' '.$n,
            'email' => "{$role}-{$n}@example.com",
            'password' => bcrypt('password'),
            'organization_id' => $organization->id,
            'role' => $role,
        ]);
    }

    /**
     * Give the member role a permission (by name).
     */
    protected function grantToMembers(string $permission): void
    {
        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->grantPermission($permission);
    }

    protected function warehouse(string $code, ?Organization $organization = null): Warehouse
    {
        return Warehouse::factory()->create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'code' => $code,
            'name' => 'Warehouse '.$code,
        ]);
    }

    protected function location(string $code, ?Warehouse $warehouse = null, ?Organization $organization = null): ProductLocation
    {
        $location = new ProductLocation;
        $location->forceFill([
            'organization_id' => ($organization ?? $this->organization)->id,
            'warehouse_id' => $warehouse?->id,
            'name' => 'Location '.$code,
            'code' => $code,
            'is_active' => true,
        ])->save();

        return $location;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function product(string $sku, int $stock = 0, ?ProductLocation $location = null, array $attributes = []): Product
    {
        return Product::factory()->create(array_merge([
            'organization_id' => $this->organization->id,
            'sku' => $sku,
            'stock' => $stock,
            'location_id' => $location?->id,
            'price' => 10,
            'purchase_price' => 4,
        ], $attributes));
    }

    /**
     * Restrict a user to some warehouses (core warehouse access).
     */
    protected function restrictTo(User $user, Warehouse ...$warehouses): void
    {
        foreach ($warehouses as $warehouse) {
            DB::table('warehouse_user')->insert([
                'warehouse_id' => $warehouse->id,
                'user_id' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Upload CSV text through the real upload route.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function upload(User $user, string $entity, string $csv, string $name = 'import.csv', array $extra = []): TestResponse
    {
        return $this->actingAs($user)->post('/p/csv-import-export/actions/imports', array_merge([
            'entity' => $entity,
            'file' => UploadedFile::fake()->createWithContent($name, $csv),
        ], $extra));
    }

    /**
     * Upload, check (dry run) with the suggested mapping, and return the run.
     *
     * @param  array<string, string>  $options
     */
    protected function uploadAndCheck(User $user, string $entity, string $csv, array $options = []): Run
    {
        $this->upload($user, $entity, $csv)->assertRedirect()->assertSessionHasNoErrors();
        $run = Run::query()->latest('id')->firstOrFail();

        $this->actingAs($user)
            ->post("/p/csv-import-export/actions/runs/{$run->id}/check", [
                'mapping' => array_map('strval', $run->mapping ?? []),
                'options' => $options,
            ])
            ->assertSessionHasNoErrors();

        return $run->fresh();
    }

    /**
     * Upload, check and import; returns the finished run.
     *
     * @param  array<string, string>  $options
     */
    protected function import(User $user, string $entity, string $csv, array $options = []): Run
    {
        $run = $this->uploadAndCheck($user, $entity, $csv, $options);
        $this->assertSame(Run::STATUS_VALIDATED, $run->status, (string) $run->message);

        $this->actingAs($user)->post("/p/csv-import-export/actions/runs/{$run->id}/commit")->assertRedirect();

        return $run->fresh();
    }

    /**
     * @param  array<int, array<int, string|int|null>>  $rows
     */
    protected function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'w+b');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($cell) => (string) $cell, $row), ',', '"', '');
        }
        rewind($handle);

        return (string) stream_get_contents($handle);
    }
}
