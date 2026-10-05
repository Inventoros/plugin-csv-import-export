<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Enums\Permission;
use Database\Factories\SupplierFactory;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class PagesAndPermissionsTest extends TestCase
{
    public function test_the_plugin_registers_its_permissions_with_core(): void
    {
        $this->assertTrue(Permissions::canRegister());

        $names = collect(Permission::grouped())->flatten(2)->filter(fn ($value) => is_string($value))->values()->all();
        foreach (array_keys(Permissions::definitions()) as $name) {
            $this->assertTrue($this->admin->hasPermission($name), "admins hold {$name}");
            $this->assertFalse($this->member->hasPermission($name), "members do not hold {$name} by default");
        }
        $this->assertNotEmpty($names);
    }

    public function test_an_admin_sees_the_hub_with_every_entity_available(): void
    {
        $this->actingAs($this->admin)
            ->get('/p/csv-import-export')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Plugin::csv-import-export/Index')
                ->has('entities', 5)
                ->where('entities.0.key', 'suppliers')
                ->where('entities.0.canImport', true)
                ->where('entities.3.key', 'stock_levels')
                ->where('can.import', true)
                ->where('can.scheduleExports', true)
                ->where('urls.upload', route('plg.csv-import-export.imports.upload')));
    }

    public function test_guests_are_sent_to_sign_in_everywhere(): void
    {
        foreach (['/p/csv-import-export', '/p/csv-import-export/templates', '/p/csv-import-export/schedules', '/p/csv-import-export/runs/1', '/p/csv-import-export/files/samples/suppliers'] as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
        }
        $this->post('/p/csv-import-export/actions/exports', ['entity' => 'suppliers', 'format' => 'csv'])->assertRedirect(route('login'));
    }

    public function test_a_member_without_plugin_permissions_is_refused(): void
    {
        $this->actingAs($this->member)->get('/p/csv-import-export')->assertForbidden();
        $this->upload($this->member, 'suppliers', $this->csv([['code', 'name'], ['S', 'N']]))->assertForbidden();
        $this->actingAs($this->member)->post('/p/csv-import-export/actions/exports', ['entity' => 'suppliers', 'format' => 'csv'])->assertForbidden();
    }

    public function test_the_plugin_permission_alone_does_not_open_records_core_hides(): void
    {
        $this->grantToMembers(Permissions::IMPORT);
        $this->grantToMembers(Permissions::EXPORT);

        $this->actingAs($this->member)->get('/p/csv-import-export')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('entities.0.canImport', false)
                ->where('entities.0.canExport', false));

        $this->upload($this->member, 'suppliers', $this->csv([['code', 'name'], ['S', 'N']]))->assertForbidden();
        $this->actingAs($this->member)->post('/p/csv-import-export/actions/exports', ['entity' => 'customers', 'format' => 'csv'])->assertForbidden();

        $this->grantToMembers('view_suppliers');
        $this->actingAs($this->member)->post('/p/csv-import-export/actions/exports', ['entity' => 'suppliers', 'format' => 'csv'])->assertRedirect();
    }

    public function test_the_menu_item_is_shared_only_with_users_who_may_open_the_page(): void
    {
        $labels = fn ($user) => collect(
            $this->actingAs($user)->get(route('dashboard'))->viewData('page')['props']['pluginMenuItems']
        )->pluck('label')->all();

        $this->assertContains('CSV Import/Export', $labels($this->admin));
        $this->assertNotContains('CSV Import/Export', $labels($this->member));

        $this->grantToMembers(Permissions::EXPORT);
        $this->assertContains('CSV Import/Export', $labels($this->member));
    }

    public function test_the_run_page_shows_mapping_preview_and_dry_run_results(): void
    {
        $this->upload($this->admin, 'suppliers', $this->csv([['Code', 'Name'], ['S1', 'Northwind'], ['S2', 'Globex']]))->assertRedirect();
        $run = Run::query()->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->get("/p/csv-import-export/runs/{$run->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Plugin::csv-import-export/Run')
                ->where('run.status', 'uploaded')
                ->where('run.headers', ['Code', 'Name'])
                ->where('preview.1.1', 'Globex')
                ->where('can.check', true)
                ->where('can.commit', false));

        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/check", ['mapping' => ['code' => '0', 'name' => '1']]);

        $this->actingAs($this->admin)->get("/p/csv-import-export/runs/{$run->id}")
            ->assertInertia(fn ($page) => $page
                ->where('run.status', 'validated')
                ->where('run.counts.created', 2)
                ->where('can.commit', true));
    }

    public function test_runs_of_another_organization_do_not_exist_for_the_user(): void
    {
        $other = $this->makeOrganization('Other');
        $otherAdmin = $this->makeUser($other, 'admin');
        $this->upload($otherAdmin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'Theirs']]));
        $theirs = Run::query()->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->get("/p/csv-import-export/runs/{$theirs->id}")->assertNotFound();
        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$theirs->id}/check", ['mapping' => ['code' => '0', 'name' => '1']])->assertNotFound();
        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$theirs->id}/commit")->assertNotFound();
        $this->actingAs($this->admin)->delete("/p/csv-import-export/actions/runs/{$theirs->id}")->assertNotFound();
        $this->actingAs($this->admin)->get("/p/csv-import-export/files/runs/{$theirs->id}/errors")->assertNotFound();

        $this->actingAs($this->admin)->get('/p/csv-import-export')
            ->assertInertia(fn ($page) => $page->has('runs', 0));
    }

    public function test_an_import_never_matches_another_organizations_records(): void
    {
        $other = $this->makeOrganization('Other');
        $theirs = SupplierFactory::new()->create(['organization_id' => $other->id, 'code' => 'SHARED', 'name' => 'Theirs']);

        $run = $this->import($this->admin, 'suppliers', $this->csv([['code', 'name'], ['SHARED', 'Ours']]));

        $this->assertSame(1, $run->created_count);
        $this->assertSame('Theirs', $theirs->fresh()->name);
    }

    public function test_the_history_hides_runs_the_viewer_may_not_see(): void
    {
        SupplierFactory::new()->create(['organization_id' => $this->organization->id]);
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/exports', ['entity' => 'suppliers', 'format' => 'csv']);
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/exports', ['entity' => 'customers', 'format' => 'csv']);

        $this->grantToMembers(Permissions::EXPORT);
        $this->grantToMembers('view_customers');

        $this->actingAs($this->member)->get('/p/csv-import-export')
            ->assertInertia(fn ($page) => $page->has('runs', 1)->where('runs.0.entity', 'customers'));
    }

    public function test_discarding_an_upload_removes_it_and_its_file(): void
    {
        $this->upload($this->admin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'N']]));
        $run = Run::query()->latest('id')->firstOrFail();
        $path = (string) $run->file_path;

        $this->actingAs($this->admin)->delete("/p/csv-import-export/actions/runs/{$run->id}")->assertRedirect(route('plg.csv-import-export.index'));

        $this->assertNull(Run::query()->find($run->id));
        $this->assertFalse(\Inventoros\Plugins\CsvImportExport\Support\Files::disk()->exists($path));
    }
}
