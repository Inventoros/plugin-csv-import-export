<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Services;

use App\Services\OrganizationMailer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inventoros\Plugins\CsvImportExport\Jobs\RunScheduledExport;
use Inventoros\Plugins\CsvImportExport\Mail\ScheduledExportMail;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\Schedule;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\PermissionLost;

/**
 * Runs scheduled exports.
 *
 * dispatchDue() is called by the scheduler every five minutes. It claims each
 * due schedule by moving its next_run_at forward in a single conditional
 * update, so overlapping scheduler runs or several servers never send the
 * same export twice, then queues the export.
 *
 * deliver() runs in the queue worker: it exports as the schedule's owner
 * (their permissions and warehouse access are checked again every time) and
 * mails the file through the organization's own mail settings, or writes it
 * to the chosen filesystem disk.
 */
final class ScheduleRunner
{
    /** Larger exports are mailed as a link to the run history instead. */
    public const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly Exporter $exporter) {}

    public function dispatchDue(?\DateTimeInterface $now = null): int
    {
        $now = $now === null ? now() : \Illuminate\Support\Carbon::instance($now);
        $dispatched = 0;

        Schedule::query()
            ->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit(100)
            ->get()
            ->each(function (Schedule $schedule) use ($now, &$dispatched): void {
                $claimed = Schedule::query()
                    ->whereKey($schedule->id)
                    ->where('next_run_at', $schedule->next_run_at)
                    ->update(['next_run_at' => $schedule->nextRunAfter($now), 'updated_at' => now()]);

                if ($claimed === 1) {
                    RunScheduledExport::dispatch($schedule->id);
                    $dispatched++;
                }
            });

        return $dispatched;
    }

    /**
     * @return 'sent'|'stored'|'skipped'|'failed'
     */
    public function deliver(Schedule $schedule): string
    {
        $run = Run::query()->create([
            'organization_id' => $schedule->organization_id,
            'user_id' => $schedule->created_by,
            'schedule_id' => $schedule->id,
            'direction' => Run::EXPORT,
            'entity' => $schedule->entity,
            'format' => $schedule->format,
            'status' => Run::STATUS_QUEUED,
        ]);

        try {
            $this->exporter->export($run);
        } catch (PermissionLost $e) {
            $run->forceFill(['status' => Run::STATUS_FAILED, 'message' => $e->getMessage(), 'finished_at' => now()])->save();

            return $this->record($schedule, 'skipped', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Scheduled export could not be created', ['schedule_id' => $schedule->id, 'error' => $e->getMessage()]);
            $run->forceFill(['status' => Run::STATUS_FAILED, 'message' => 'The export could not be created.', 'finished_at' => now()])->save();

            return $this->record($schedule, 'failed', 'The export could not be created. See the run history.');
        }

        $run->refresh();

        try {
            return $schedule->destination === Schedule::STORAGE
                ? $this->store($schedule, $run)
                : $this->mail($schedule, $run);
        } catch (\Throwable $e) {
            Log::error('Scheduled export could not be delivered', [
                'schedule_id' => $schedule->id,
                'organization_id' => $schedule->organization_id,
                'error' => $e->getMessage(),
            ]);

            return $this->record($schedule, 'failed', 'The export was created but could not be delivered. See the run history.');
        }
    }

    private function mail(Schedule $schedule, Run $run): string
    {
        $recipients = array_values(array_filter((array) $schedule->recipients, fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));
        if ($recipients === []) {
            return $this->record($schedule, 'skipped', 'The schedule has no recipients.');
        }

        $path = Files::absolute((string) $run->file_path);
        $small = is_file($path) && filesize($path) <= self::MAX_ATTACHMENT_BYTES;

        $make = fn () => new ScheduledExportMail(
            $schedule->name,
            str_replace('_', ' ', $schedule->entity),
            $run->total_rows,
            $small ? Files::exportName($run) : null,
            $small ? (string) file_get_contents($path) : null,
            $run->format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv',
            route('plg.csv-import-export.runs.show', ['run' => $run->id]),
        );

        $mailer = class_exists(OrganizationMailer::class) ? OrganizationMailer::for($schedule->organization_id) : null;

        foreach ($recipients as $email) {
            // A fresh mailable per recipient: build() attaches the file.
            Mail::mailer($mailer)->to($email)->send($make());
        }

        return $this->record($schedule, 'sent', count($recipients).' '.(count($recipients) === 1 ? 'recipient' : 'recipients'));
    }

    private function store(Schedule $schedule, Run $run): string
    {
        if (! self::diskAllowed((string) $schedule->disk)) {
            return $this->record($schedule, 'failed', 'The storage disk is not available.');
        }

        $target = self::expandPath((string) ($schedule->path ?: self::DEFAULT_PATH), $schedule, $run);
        $stream = fopen(Files::absolute((string) $run->file_path), 'rb');

        try {
            if (! is_resource($stream) || ! Storage::disk((string) $schedule->disk)->writeStream($target, $stream)) {
                return $this->record($schedule, 'failed', 'The export could not be written to the storage disk.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $this->record($schedule, 'stored', $schedule->disk.': '.$target);
    }

    public const DEFAULT_PATH = 'inventoros-exports/{entity}-{date}.{format}';

    /**
     * Disks a schedule may write to: any configured disk except "public",
     * which is served to the web.
     *
     * @return array<int, string>
     */
    public static function disks(): array
    {
        return array_values(array_filter(
            array_keys((array) config('filesystems.disks', [])),
            fn ($name) => is_string($name) && $name !== 'public',
        ));
    }

    public static function diskAllowed(string $disk): bool
    {
        return in_array($disk, self::disks(), true);
    }

    /**
     * Whether a path template is safe: relative, no "..", plain characters.
     */
    public static function pathAllowed(string $path): bool
    {
        return preg_match('#^[A-Za-z0-9_\-./{}]+$#', $path) === 1
            && ! str_starts_with($path, '/')
            && ! str_contains($path, '..');
    }

    public static function expandPath(string $template, Schedule $schedule, Run $run): string
    {
        return strtr($template, [
            '{entity}' => str_replace('_', '-', $schedule->entity),
            '{date}' => now()->format('Y-m-d'),
            '{time}' => now()->format('His'),
            '{format}' => $schedule->format,
            '{schedule}' => (string) $schedule->id,
            '{run}' => (string) $run->id,
        ]);
    }

    private function record(Schedule $schedule, string $status, string $message): string
    {
        $schedule->forceFill([
            'last_run_at' => now(),
            'last_status' => $status,
            'last_message' => mb_substr($message, 0, 255),
        ])->save();

        return $status;
    }
}
