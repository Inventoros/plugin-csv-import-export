<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Carbon\CarbonImmutable;
use Database\Factories\SupplierFactory;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inventoros\Plugins\CsvImportExport\Jobs\RunScheduledExport;
use Inventoros\Plugins\CsvImportExport\Mail\ScheduledExportMail;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\Schedule;
use Inventoros\Plugins\CsvImportExport\Services\ScheduleRunner;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class SchedulesTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Nightly suppliers',
            'entity' => 'suppliers',
            'format' => 'csv',
            'frequency' => 'daily',
            'time_of_day' => '06:30',
            'destination' => 'email',
            'recipients' => 'buyer@example.com, Boss@Example.com',
            'is_active' => true,
        ], $overrides);
    }

    public function test_a_schedule_is_saved_with_its_next_run_in_the_organization_timezone(): void
    {
        $this->organization->forceFill(['timezone' => 'America/Toronto'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00:00', 'UTC'));

        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload())->assertSessionHasNoErrors();

        $schedule = Schedule::query()->firstOrFail();
        $this->assertSame(['buyer@example.com', 'boss@example.com'], $schedule->recipients);
        // 06:30 in Toronto (UTC-4 in October) is 10:30 UTC; today's has passed.
        $this->assertSame('2026-10-06 10:30:00', $schedule->next_run_at->utc()->format('Y-m-d H:i:s'));

        $schedule->forceFill(['frequency' => 'weekly', 'day_of_week' => 1])->save();
        $this->assertSame('2026-10-12 10:30:00', $schedule->nextRunAfter(now())->format('Y-m-d H:i:s'), 'next Monday');
    }

    public function test_schedules_keep_their_local_time_after_a_skipped_hour(): void
    {
        $this->organization->forceFill(['timezone' => 'America/Toronto'])->save();
        $schedule = new Schedule(['organization_id' => $this->organization->id, 'frequency' => 'daily', 'time_of_day' => '02:30']);
        $after = CarbonImmutable::parse('2026-03-08 16:00', 'UTC');

        $this->assertSame('2026-03-09 06:30', $schedule->nextRunAfter($after)->format('Y-m-d H:i'));
        $schedule->forceFill(['frequency' => 'weekly', 'day_of_week' => 0]);
        $this->assertSame('2026-03-15 06:30', $schedule->nextRunAfter($after)->format('Y-m-d H:i'));
    }

    public function test_bad_destinations_are_refused(): void
    {
        $post = fn (array $overrides) => $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload($overrides));

        $post(['recipients' => 'not-an-email'])->assertSessionHasErrors('recipients.0');
        $post(['recipients' => implode(',', array_map(fn ($i) => "u{$i}@example.com", range(1, 11)))])->assertSessionHasErrors('recipients');
        $post(['destination' => 'storage', 'disk' => 'public'])->assertSessionHasErrors('disk');
        $post(['destination' => 'storage', 'disk' => 'local', 'path' => '../../etc/passwd'])->assertSessionHasErrors('path');
        $post(['destination' => 'storage', 'disk' => 'local', 'path' => '/absolute.csv'])->assertSessionHasErrors('path');
        $post(['time_of_day' => '25:00'])->assertSessionHasErrors('time_of_day');
        $post(['frequency' => 'weekly'])->assertSessionHasErrors('day_of_week');

        $this->assertSame(0, Schedule::query()->count());
    }

    public function test_due_schedules_are_claimed_once_even_when_the_scheduler_overlaps(): void
    {
        Queue::fake();
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload());
        $schedule = Schedule::query()->firstOrFail();
        $schedule->forceFill(['next_run_at' => now()->subMinute()])->save();

        $runner = app(ScheduleRunner::class);
        $this->assertSame(1, $runner->dispatchDue());
        $this->assertSame(0, $runner->dispatchDue());

        Queue::assertPushed(RunScheduledExport::class, 1);
        $this->assertTrue($schedule->fresh()->next_run_at->isFuture());
    }

    public function test_a_scheduled_export_is_mailed_through_the_organization_mailer_with_the_file(): void
    {
        Mail::fake();
        SupplierFactory::new()->count(2)->create(['organization_id' => $this->organization->id]);
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload());
        $schedule = Schedule::query()->firstOrFail();

        $this->assertSame('sent', app(ScheduleRunner::class)->deliver($schedule));

        Mail::assertSent(ScheduledExportMail::class, 2);
        Mail::assertSent(ScheduledExportMail::class, fn (ScheduledExportMail $mail) => $mail->hasTo('buyer@example.com')
            && $mail->rows === 2
            && str_starts_with((string) $mail->filename, 'inventoros-suppliers-'));

        $run = Run::query()->where('schedule_id', $schedule->id)->firstOrFail();
        $this->assertSame(Run::STATUS_COMPLETED, $run->status);
        $this->assertSame('sent', $schedule->fresh()->last_status);
    }

    public function test_a_failed_storage_write_is_not_reported_as_stored(): void
    {
        config(['filesystems.disks.exports' => ['driver' => 'local']]);
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('writeStream')->once()->andReturn(false);
        Storage::set('exports', $disk);
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload([
            'destination' => 'storage', 'disk' => 'exports', 'recipients' => null,
        ]))->assertSessionHasNoErrors();

        $schedule = Schedule::query()->sole();
        $this->assertSame('failed', app(ScheduleRunner::class)->deliver($schedule));
        $this->assertSame('failed', $schedule->fresh()->last_status);
    }

    public function test_a_scheduled_export_can_be_written_to_a_storage_disk(): void
    {
        config(['filesystems.disks.exports' => ['driver' => 'local', 'root' => storage_path('framework/testing/exports')]]);
        Storage::fake('exports');
        SupplierFactory::new()->create(['organization_id' => $this->organization->id]);

        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload([
            'destination' => 'storage', 'disk' => 'exports', 'path' => 'feeds/{entity}-{date}.{format}', 'recipients' => null,
        ]))->assertSessionHasNoErrors();

        $schedule = Schedule::query()->firstOrFail();
        $this->assertSame('stored', app(ScheduleRunner::class)->deliver($schedule));

        Storage::disk('exports')->assertExists('feeds/suppliers-'.now()->format('Y-m-d').'.csv');
    }

    public function test_a_schedule_whose_owner_lost_permission_is_skipped(): void
    {
        Mail::fake();
        $this->grantToMembers(Permissions::SCHEDULE_EXPORTS);
        $this->grantToMembers('view_suppliers');
        $this->actingAs($this->member)->post('/p/csv-import-export/actions/schedules', $this->payload())->assertSessionHasNoErrors();
        $schedule = Schedule::query()->firstOrFail();

        $role = \App\Models\Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::SCHEDULE_EXPORTS]]);

        $this->assertSame('skipped', app(ScheduleRunner::class)->deliver($schedule->fresh()));
        Mail::assertNothingSent();
        $this->assertStringContainsString('no longer has permission', (string) $schedule->fresh()->last_message);
    }

    public function test_schedules_are_private_to_their_organization_and_permission(): void
    {
        $other = $this->makeOrganization('Other');
        $otherAdmin = $this->makeUser($other, 'admin');
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/schedules', $this->payload());
        $schedule = Schedule::query()->firstOrFail();

        $this->actingAs($otherAdmin)->put("/p/csv-import-export/actions/schedules/{$schedule->id}", $this->payload(['name' => 'Hijack']))->assertNotFound();
        $this->actingAs($otherAdmin)->post("/p/csv-import-export/actions/schedules/{$schedule->id}/run")->assertNotFound();
        $this->actingAs($otherAdmin)->get('/p/csv-import-export/schedules')->assertInertia(fn ($page) => $page->has('schedules', 0));

        $this->grantToMembers(Permissions::EXPORT);
        $this->actingAs($this->member)->get('/p/csv-import-export/schedules')->assertForbidden();
        $this->actingAs($this->member)->post('/p/csv-import-export/actions/schedules', $this->payload())->assertForbidden();
    }

    public function test_the_scheduler_runs_the_plugin_commands(): void
    {
        $commands = collect(app(ConsoleSchedule::class)->events())->map(fn ($event) => (string) $event->command);

        $this->assertTrue($commands->contains(fn ($command) => str_contains($command, 'csv-import-export:run-schedules')));
        $this->assertTrue($commands->contains(fn ($command) => str_contains($command, 'csv-import-export:prune')));

        $this->artisan('csv-import-export:run-schedules')->assertSuccessful();
    }

    public function test_prune_deletes_old_files_and_keeps_the_history(): void
    {
        SupplierFactory::new()->create(['organization_id' => $this->organization->id]);
        $this->actingAs($this->admin)->post('/p/csv-import-export/actions/exports', ['entity' => 'suppliers', 'format' => 'csv']);
        $export = Run::query()->latest('id')->firstOrFail();
        $this->upload($this->admin, 'suppliers', $this->csv([['code', 'name'], ['S1', 'N']]));
        $upload = Run::query()->latest('id')->firstOrFail();

        Run::query()->update(['created_at' => now()->subDays(40)]);

        $this->artisan('csv-import-export:prune', ['--days' => 30])->assertSuccessful();

        $this->assertNull($export->fresh()->file_path);
        $this->assertFalse(\Inventoros\Plugins\CsvImportExport\Support\Files::disk()->exists((string) $export->file_path));
        $this->assertNull(Run::query()->find($upload->id), 'an upload never imported is removed');
        $this->artisan('csv-import-export:prune', ['--days' => 0])->assertFailed();
    }
}
