<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use App\Models\Auth\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\RunError;
use Inventoros\Plugins\CsvImportExport\Models\Schedule;
use Inventoros\Plugins\CsvImportExport\Models\Template;
use Inventoros\Plugins\CsvImportExport\Services\Mapping;
use Inventoros\Plugins\CsvImportExport\Services\ScheduleRunner;
use Inventoros\Plugins\CsvImportExport\Support\FileProblem;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Support\SpreadsheetReader;

/**
 * Props of the plugin's pages. register_page() calls these per request,
 * only for users who passed the page's permission check; each one still
 * scopes everything to the viewer's organization and permissions.
 */
final class PageProps
{
    private const HISTORY_SIZE = 50;

    private const ERRORS_SHOWN = 100;

    /**
     * @return array<string, mixed>
     */
    public static function index(Request $request, User $user): array
    {
        $mayImport = Permissions::allows($user, Permissions::IMPORT);
        $mayExport = Permissions::allows($user, Permissions::EXPORT);
        $organizationId = (int) $user->organization_id;

        $runs = Run::query()
            ->forOrganization($organizationId)
            ->with('user:id,name')
            ->latest('id')
            ->limit(self::HISTORY_SIZE)
            ->get()
            ->filter(fn (Run $run) => Access::mayView($user, $run))
            ->values()
            ->map(fn (Run $run) => self::runSummary($run))
            ->all();

        return [
            'entities' => Registry::describe($user, $mayImport, $mayExport),
            'formats' => Registry::FORMATS,
            'runs' => $runs,
            'templates' => Template::query()->forOrganization($organizationId)->orderBy('name')
                ->get(['id', 'entity', 'name'])->toArray(),
            'limits' => ['maxMegabytes' => (int) (Files::MAX_UPLOAD_KB / 1024), 'maxRows' => Files::MAX_ROWS],
            'can' => [
                'import' => $mayImport,
                'export' => $mayExport,
                'manageTemplates' => Permissions::allows($user, Permissions::MANAGE_TEMPLATES),
                'scheduleExports' => Permissions::allows($user, Permissions::SCHEDULE_EXPORTS),
            ],
            'urls' => [
                'upload' => route('plg.csv-import-export.imports.upload'),
                'export' => route('plg.csv-import-export.exports.store'),
                'templates' => Route::has('plg.csv-import-export.templates') ? route('plg.csv-import-export.templates') : null,
                'schedules' => Route::has('plg.csv-import-export.schedules') ? route('plg.csv-import-export.schedules') : null,
                'sample' => route('plg.csv-import-export.files.sample', ['entity' => '__entity__']),
                'run' => route('plg.csv-import-export.runs.show', ['run' => '__run__']),
                'coreImportExport' => Route::has('import-export.index') && $user->hasAnyPermission(['import_data', 'export_data'])
                    ? route('import-export.index')
                    : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(Request $request, User $user): array
    {
        $run = Access::run($user, $request->route('run'));
        Access::authorizeView($user, $run);
        $run->loadMissing('user:id,name');

        $entity = Registry::get($run->entity);
        $props = [
            'run' => self::runSummary($run) + [
                'headers' => $run->headers ?? [],
                'mapping' => (object) ($run->mapping ?? []),
                'options' => (object) ($run->options ?? []),
                'message' => $run->message,
                'committedRows' => $run->committed_rows,
            ],
            'entity' => [
                'key' => $entity->key(),
                'fields' => array_map(fn ($field) => $field->toArray(), $entity->fields()),
                'options' => $entity->options(),
                'rules' => $entity->mappingRules(),
            ],
            'preview' => [],
            'templates' => [],
            'errors' => [],
            'can' => [
                'check' => false,
                'commit' => false,
                'discard' => false,
                'download' => false,
                'saveTemplate' => Permissions::allows($user, Permissions::MANAGE_TEMPLATES),
            ],
            'urls' => [
                'index' => route('plg.csv-import-export.index'),
                'check' => route('plg.csv-import-export.runs.check', ['run' => $run->id]),
                'commit' => route('plg.csv-import-export.runs.commit', ['run' => $run->id]),
                'discard' => route('plg.csv-import-export.runs.discard', ['run' => $run->id]),
                'errors' => route('plg.csv-import-export.files.errors', ['run' => $run->id]),
                'download' => route('plg.csv-import-export.files.export', ['run' => $run->id]),
            ],
        ];

        if ($run->isImport()) {
            $notStarted = in_array($run->status, [Run::STATUS_UPLOADED, Run::STATUS_VALIDATED, Run::STATUS_FAILED], true) && $run->committed_rows === 0;
            $props['can']['check'] = $notStarted && $run->file_path !== null;
            $props['can']['commit'] = $run->status === Run::STATUS_VALIDATED;
            $props['can']['discard'] = $notStarted;

            if ($notStarted && $run->file_path !== null && Files::disk()->exists($run->file_path)) {
                try {
                    $props['preview'] = SpreadsheetReader::preview(Files::absolute($run->file_path), $run->format)['rows'];
                } catch (FileProblem) {
                    $props['preview'] = [];
                }
            }

            $props['templates'] = Template::query()
                ->forOrganization((int) $user->organization_id)
                ->where('entity', $run->entity)
                ->orderBy('name')
                ->get(['id', 'name', 'mapping', 'options'])
                ->map(fn (Template $template) => [
                    'id' => $template->id,
                    'name' => $template->name,
                    'mapping' => (object) Mapping::fromTemplate($template->mapping, $run->headers ?? []),
                    'options' => (object) ($template->options ?? []),
                ])
                ->all();

            $props['errors'] = RunError::query()
                ->where('run_id', $run->id)
                ->orderBy('row_number')
                ->orderBy('id')
                ->limit(self::ERRORS_SHOWN)
                ->get(['row_number', 'field', 'message', 'phase'])
                ->map(fn (RunError $error) => [
                    'line' => $error->row_number,
                    'field' => $error->field,
                    'message' => $error->message,
                    'phase' => $error->phase,
                ])
                ->all();
        } else {
            $props['can']['download'] = $run->status === Run::STATUS_COMPLETED
                && $run->file_path !== null
                && Access::mayDownload($user, $run);
        }

        return $props;
    }

    /**
     * @return array<string, mixed>
     */
    public static function templates(User $user): array
    {
        $organizationId = (int) $user->organization_id;

        return [
            'templates' => Template::query()->forOrganization($organizationId)
                ->orderBy('entity')->orderBy('name')
                ->get(['id', 'entity', 'name', 'mapping', 'options', 'updated_at'])
                ->map(fn (Template $template) => [
                    'id' => $template->id,
                    'entity' => $template->entity,
                    'name' => $template->name,
                    'mapping' => (object) $template->mapping,
                    'options' => (object) ($template->options ?? []),
                    'updatedAt' => $template->updated_at?->toIso8601String(),
                ])
                ->all(),
            'entities' => Registry::describe($user, true, false),
            'urls' => [
                'index' => route('plg.csv-import-export.index'),
                'store' => route('plg.csv-import-export.templates.store'),
                'update' => route('plg.csv-import-export.templates.update', ['template' => '__id__']),
                'destroy' => route('plg.csv-import-export.templates.destroy', ['template' => '__id__']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schedules(User $user): array
    {
        $organizationId = (int) $user->organization_id;

        return [
            'schedules' => Schedule::query()->forOrganization($organizationId)
                ->orderBy('name')
                ->get()
                ->map(fn (Schedule $schedule) => [
                    'id' => $schedule->id,
                    'name' => $schedule->name,
                    'entity' => $schedule->entity,
                    'format' => $schedule->format,
                    'frequency' => $schedule->frequency,
                    'dayOfWeek' => $schedule->day_of_week,
                    'timeOfDay' => $schedule->time_of_day,
                    'destination' => $schedule->destination,
                    'recipients' => $schedule->recipients ?? [],
                    'disk' => $schedule->disk,
                    'path' => $schedule->path,
                    'isActive' => $schedule->is_active,
                    'nextRunAt' => $schedule->next_run_at?->toIso8601String(),
                    'lastRunAt' => $schedule->last_run_at?->toIso8601String(),
                    'lastStatus' => $schedule->last_status,
                    'lastMessage' => $schedule->last_message,
                ])
                ->all(),
            'entities' => array_values(array_filter(
                Registry::describe($user, false, true),
                fn (array $entity) => $entity['canExport'],
            )),
            'formats' => Registry::FORMATS,
            'disks' => ScheduleRunner::disks(),
            'defaultPath' => ScheduleRunner::DEFAULT_PATH,
            'timezone' => (string) (Organization::query()->whereKey($organizationId)->value('timezone') ?: 'UTC'),
            'urls' => [
                'index' => route('plg.csv-import-export.index'),
                'store' => route('plg.csv-import-export.schedules.store'),
                'update' => route('plg.csv-import-export.schedules.update', ['schedule' => '__id__']),
                'destroy' => route('plg.csv-import-export.schedules.destroy', ['schedule' => '__id__']),
                'run' => route('plg.csv-import-export.schedules.run', ['schedule' => '__id__']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function runSummary(Run $run): array
    {
        $total = max(0, $run->total_rows);
        $done = $run->status === Run::STATUS_IMPORTING || $run->status === Run::STATUS_QUEUED
            ? $run->committed_rows
            : $run->processed_rows;

        return [
            'id' => $run->id,
            'direction' => $run->direction,
            'entity' => $run->entity,
            'format' => $run->format,
            'status' => $run->status,
            'active' => $run->isActive(),
            'fileName' => $run->original_name,
            'scheduled' => $run->schedule_id !== null,
            'user' => $run->user?->name,
            'totalRows' => $total,
            'doneRows' => $done,
            'progress' => $run->status === Run::STATUS_COMPLETED ? 100 : ($total > 0 ? (int) floor(min($done, $total) * 100 / $total) : 0),
            'counts' => [
                'created' => $run->created_count,
                'updated' => $run->updated_count,
                'unchanged' => $run->unchanged_count,
                'held' => $run->held_count,
                'errors' => $run->error_count,
            ],
            'createdAt' => $run->created_at?->toIso8601String(),
            'finishedAt' => $run->finished_at?->toIso8601String(),
        ];
    }
}
