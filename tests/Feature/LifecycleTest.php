<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Customer;
use App\Models\Inventory\Product;
use App\Models\Inventory\Supplier;
use App\Models\Plugin;
use App\Models\Role;
use App\Services\PluginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\Template;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\Migrations;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class LifecycleTest extends TestCase
{
    private const TABLES = [
        'plg_csv_import_export_templates',
        'plg_csv_import_export_schedules',
        'plg_csv_import_export_runs',
        'plg_csv_import_export_run_errors',
    ];

    public function test_activation_marks_the_plugin_active_and_creates_its_tables(): void
    {
        $this->assertTrue((bool) Plugin::where('slug', 'csv-import-export')->value('is_active'));

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist after activation");
        }
    }

    public function test_migrations_are_recorded_under_the_plugin_prefix(): void
    {
        $ran = DB::table('migrations')->where('migration', 'like', '%_plg_csv_import_export_%')->pluck('migration');

        $this->assertCount(4, $ran);
    }

    public function test_deactivating_keeps_the_data_and_reactivating_is_idempotent(): void
    {
        $template = Template::query()->create([
            'organization_id' => $this->organization->id,
            'entity' => 'suppliers',
            'name' => 'Kept',
            'mapping' => ['name' => 'Supplier'],
        ]);

        $plugins = app(PluginService::class);
        $plugins->deactivatePlugin('csv-import-export');

        $this->assertFalse((bool) Plugin::where('slug', 'csv-import-export')->value('is_active'));
        $this->assertTrue(Schema::hasTable('plg_csv_import_export_templates'));

        $plugins->activatePlugin('csv-import-export');

        $this->assertSame('Kept', Template::query()->find($template->id)?->name);
        $this->assertSame(4, DB::table('migrations')->where('migration', 'like', '%_plg_csv_import_export_%')->count());
    }

    public function test_uninstall_removes_only_what_the_plugin_created(): void
    {
        $product = Product::factory()->create(['organization_id' => $this->organization->id]);

        // Data the plugin imported belongs to core and must survive.
        $this->import($this->admin, 'suppliers', $this->csv([['code', 'name'], ['SUP-1', 'Northwind']]));
        $this->import($this->admin, 'customers', $this->csv([['code', 'name'], ['C-1', 'Jane']]));
        $this->assertTrue(Files::disk()->exists(Files::ROOT));

        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::IMPORT, Permissions::EXPORT]]);

        $coreMigrations = DB::table('migrations')->where('migration', 'not like', '%_plg_csv_import_export_%')->count();

        $this->runUninstallHook();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped on uninstall");
        }

        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%_plg_csv_import_export_%')->count());
        $this->assertSame($coreMigrations, DB::table('migrations')->count());
        $this->assertSame(['view_products'], $role->fresh()->permissions);
        $this->assertFalse(Files::disk()->exists(Files::ROOT), 'the plugin files are deleted');
        $this->assertNotNull(Product::find($product->id), 'core data must survive uninstall');
        $this->assertSame(1, Supplier::withoutGlobalScopes()->where('code', 'SUP-1')->count());
        $this->assertSame(1, Customer::withoutGlobalScopes()->where('code', 'C-1')->count());
    }

    public function test_uninstall_is_safe_to_run_twice(): void
    {
        $this->runUninstallHook();
        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_csv_import_export_runs'));
    }

    public function test_upgrading_from_an_install_with_existing_runs_keeps_them(): void
    {
        $run = Run::query()->create([
            'organization_id' => $this->organization->id,
            'direction' => Run::EXPORT,
            'entity' => 'suppliers',
            'format' => 'csv',
            'status' => Run::STATUS_COMPLETED,
        ]);

        // An update deactivates, swaps the files and activates again; the
        // migrator only runs what is pending.
        app(PluginService::class)->deactivatePlugin('csv-import-export');
        Migrations::run();
        app(PluginService::class)->activatePlugin('csv-import-export');

        $this->assertNotNull(Run::query()->find($run->id));
    }

    public function test_the_migrations_path_points_at_the_plugin(): void
    {
        $this->assertDirectoryExists(Migrations::path());
        $this->assertCount(4, glob(Migrations::path().'/*_plg_csv_import_export_*.php'));
    }

    /**
     * Run hooks/uninstall.php the way PluginService::deletePlugin() does,
     * without deleting the plugin folder the test suite is running from.
     */
    private function runUninstallHook(): void
    {
        $this->forgetMigratedState();

        (static function (string $file): void {
            require $file;
        })(dirname(__DIR__, 2).'/hooks/uninstall.php');
    }
}
