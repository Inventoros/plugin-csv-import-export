<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\CsvImportExport\Jobs\ProcessImport;
use Inventoros\Plugins\CsvImportExport\Jobs\RunExport;
use Inventoros\Plugins\CsvImportExport\Jobs\ValidateImport;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Services\ImportProcessor;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;
use RuntimeException;

/**
 * Retries, duplicate requests and lost permissions: an import applies each
 * row exactly once, whatever happens to the worker.
 */
final class ReliabilityTest extends TestCase
{
    public function test_a_crashed_import_resumes_without_applying_any_row_twice(): void
    {
        $products = [];
        foreach (['A', 'B', 'C', 'D'] as $sku) {
            $products[$sku] = $this->product($sku, 10);
        }

        $run = $this->uploadAndCheck($this->admin, 'stock_levels', $this->csv([
            ['sku', 'quantity'], ['A', '1'], ['B', '1'], ['C', '1'], ['D', '1'],
        ]), ['stock_mode' => 'adjust']);
        $run->forceFill(['status' => Run::STATUS_QUEUED])->save();

        // The worker dies while booking the third row.
        $crash = true;
        $seen = 0;
        StockAdjustment::creating(function () use (&$crash, &$seen): void {
            if ($crash && ++$seen === 3) {
                throw new RuntimeException('worker died');
            }
        });

        try {
            app(ImportProcessor::class)->import($run->fresh());
            $this->fail('the import should have crashed');
        } catch (RuntimeException $e) {
            $this->assertSame('worker died', $e->getMessage());
        }

        $partial = $run->fresh();
        $this->assertSame(Run::STATUS_IMPORTING, $partial->status);
        $this->assertSame(2, $partial->committed_rows);
        $this->assertSame(2, StockAdjustment::query()->count());

        // The queue retries the job.
        $crash = false;
        app(ImportProcessor::class)->import($partial);

        $done = $run->fresh();
        $this->assertSame(Run::STATUS_COMPLETED, $done->status);
        $this->assertSame(4, $done->updated_count);
        $this->assertSame(4, $done->committed_rows);
        $this->assertSame(4, StockAdjustment::query()->count());
        foreach ($products as $product) {
            $this->assertSame(11, $product->fresh()->stock, "{$product->sku} moved exactly once");
        }
    }

    public function test_running_a_finished_import_again_does_nothing(): void
    {
        $widget = $this->product('W', 10);
        $run = $this->import($this->admin, 'stock_levels', $this->csv([['sku', 'quantity'], ['W', '3']]), ['stock_mode' => 'adjust']);
        $this->assertSame(Run::STATUS_COMPLETED, $run->status);

        (new ProcessImport($run->id))->handle();
        app(ImportProcessor::class)->import($run->fresh());

        $this->assertSame(13, $widget->fresh()->stock);
        $this->assertSame(1, StockAdjustment::query()->count());
    }

    public function test_a_double_submitted_import_is_queued_once(): void
    {
        $run = $this->uploadAndCheck($this->admin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'One']]));

        Queue::fake();

        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/commit")->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/p/csv-import-export/actions/runs/{$run->id}/commit")->assertSessionHas('error');

        Queue::assertPushed(ProcessImport::class, 1);
        $this->assertSame(Run::STATUS_QUEUED, $run->fresh()->status);
    }

    public function test_a_started_import_can_no_longer_be_remapped_or_discarded(): void
    {
        $run = $this->import($this->admin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'One']]));

        $this->actingAs($this->admin)
            ->post("/p/csv-import-export/actions/runs/{$run->id}/check", ['mapping' => ['code' => '0', 'name' => '1']])
            ->assertSessionHas('error');
        $this->actingAs($this->admin)->delete("/p/csv-import-export/actions/runs/{$run->id}")->assertSessionHas('error');

        $this->assertNotNull(Run::query()->find($run->id));
    }

    public function test_an_import_whose_owner_lost_permission_fails_without_touching_data(): void
    {
        $this->grantToMembers(Permissions::IMPORT);
        $this->grantToMembers('create_suppliers');

        $run = $this->uploadAndCheck($this->member, 'suppliers', $this->csv([['code', 'name'], ['S1', 'One']]));

        Queue::fake();
        $this->actingAs($this->member)->post("/p/csv-import-export/actions/runs/{$run->id}/commit");

        // The permission is taken away while the job waits in the queue.
        $role = \App\Models\Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::IMPORT]]);

        $job = new ProcessImport($run->id);
        $job->handle();

        $failed = $run->fresh();
        $this->assertSame(Run::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('no longer has permission', (string) $failed->message);
        $this->assertSame(0, \App\Models\Inventory\Supplier::withoutGlobalScopes()->count());
    }

    public function test_an_unexpected_failure_marks_the_run_failed_with_a_plain_message(): void
    {
        $run = Run::query()->create([
            'organization_id' => $this->organization->id,
            'user_id' => $this->admin->id,
            'direction' => Run::EXPORT,
            'entity' => 'suppliers',
            'format' => 'csv',
            'status' => Run::STATUS_EXPORTING,
        ]);

        (new RunExport($run->id))->failed(new RuntimeException('SQLSTATE[HY000] secret details'));

        $failed = $run->fresh();
        $this->assertSame(Run::STATUS_FAILED, $failed->status);
        $this->assertStringNotContainsString('SQLSTATE', (string) $failed->message);
    }

    public function test_a_missing_upload_fails_the_check_with_its_reason(): void
    {
        $this->upload($this->admin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'One']]));
        $run = Run::query()->latest('id')->firstOrFail();
        \Inventoros\Plugins\CsvImportExport\Support\Files::delete($run->file_path);

        (new ValidateImport($run->id))->handle();

        $this->assertSame(Run::STATUS_FAILED, $run->fresh()->status);
        $this->assertStringContainsString('no longer available', (string) $run->fresh()->message);
    }

    public function test_jobs_carry_only_the_run_id_and_are_unique_per_run(): void
    {
        $job = new ProcessImport(42);

        $this->assertSame(['runId' => 42], array_intersect_key(get_object_vars($job), ['runId' => true]));
        $this->assertSame(ProcessImport::class.':42', $job->uniqueId());
        $this->assertNotSame((new ValidateImport(42))->uniqueId(), $job->uniqueId());
    }
}
