<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\Template;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class TemplatesTest extends TestCase
{
    public function test_a_mapping_can_be_saved_while_checking_and_reused_on_the_next_upload(): void
    {
        $file = $this->csv([['Vendor #', 'Company', 'Mail'], ['S1', 'Northwind', 'a@example.com']]);
        $this->upload($this->admin, 'suppliers', $file)->assertRedirect();
        $run = Run::query()->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/check", [
            'mapping' => ['code' => '0', 'name' => '1', 'email' => '2'],
            'options' => ['mode' => 'update_only'],
            'template_name' => 'Northwind feed',
        ])->assertSessionHasNoErrors();

        $template = Template::query()->where('name', 'Northwind feed')->firstOrFail();
        $this->assertSame(['code' => 'Vendor #', 'name' => 'Company', 'email' => 'Mail'], $template->mapping);
        $this->assertSame('update_only', $template->options['mode']);

        // Same headers in another order.
        $this->upload($this->admin, 'suppliers', $this->csv([['Mail', 'Company', 'Vendor #'], ['b@example.com', 'Globex', 'S2']]), 'next.csv', [
            'template_id' => $template->id,
        ])->assertRedirect();

        $next = Run::query()->latest('id')->firstOrFail();
        $this->assertSame(['code' => 2, 'name' => 1, 'email' => 0], $next->mapping);
        $this->assertSame('update_only', $next->options['mode']);
    }

    public function test_templates_are_managed_on_their_page(): void
    {
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/templates', [
            'entity' => 'customers',
            'name' => 'CRM export',
            'mapping' => ['code' => 'Account', 'name' => 'Full name', 'unknown' => 'x', 'email' => ''],
        ])->assertSessionHasNoErrors();

        $template = Template::query()->firstOrFail();
        $this->assertSame(['code' => 'Account', 'name' => 'Full name'], $template->mapping);

        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/templates', [
            'entity' => 'customers', 'name' => 'CRM export', 'mapping' => ['code' => 'A'],
        ])->assertSessionHasErrors('name');

        $this->actingAs($this->admin)->put("/p/csv-import-export/actions/templates/{$template->id}", [
            'name' => 'CRM v2', 'mapping' => ['code' => 'Account ID'],
        ])->assertSessionHasNoErrors();
        $this->assertSame('CRM v2', $template->fresh()->name);

        $this->actingAs($this->admin)->get('/p/csv-import-export/templates')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Plugin::csv-import-export/Templates')->has('templates', 1));

        $this->actingAs($this->admin)->delete("/p/csv-import-export/actions/templates/{$template->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, Template::query()->count());
    }

    public function test_templates_need_their_permission_and_stay_in_their_organization(): void
    {
        $other = $this->makeOrganization('Other');
        $theirs = Template::query()->create(['organization_id' => $other->id, 'entity' => 'suppliers', 'name' => 'Theirs', 'mapping' => ['code' => 'c']]);

        $this->actingAs($this->admin)->get('/p/csv-import-export/templates')
            ->assertInertia(fn ($page) => $page->has('templates', 0));
        $this->actingAs($this->admin)->put("/p/csv-import-export/actions/templates/{$theirs->id}", ['name' => 'Mine', 'mapping' => ['code' => 'c']])->assertNotFound();
        $this->actingAs($this->admin)->delete("/p/csv-import-export/actions/templates/{$theirs->id}")->assertNotFound();

        $this->grantToMembers(Permissions::IMPORT);
        $this->actingAs($this->member)->get('/p/csv-import-export/templates')->assertForbidden();
        $this->actingAs($this->member)->post('/p/csv-import-export/actions/templates', ['entity' => 'suppliers', 'name' => 'X', 'mapping' => ['code' => 'c']])->assertForbidden();

        // Applying another organization's template on upload is ignored.
        $this->grantToMembers('create_suppliers');
        $this->upload($this->member, 'suppliers', $this->csv([['c', 'name'], ['S1', 'N']]), 'f.csv', ['template_id' => $theirs->id])->assertRedirect();
        $this->assertSame(['name' => 1], Run::query()->latest('id')->firstOrFail()->mapping);
    }
}
