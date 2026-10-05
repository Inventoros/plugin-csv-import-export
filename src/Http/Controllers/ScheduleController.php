<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Jobs\RunScheduledExport;
use Inventoros\Plugins\CsvImportExport\Models\Schedule;
use Inventoros\Plugins\CsvImportExport\Services\ScheduleRunner;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;

/**
 * Scheduled exports. A schedule exports as the person who created (or last
 * changed) it, with their permissions checked again on every run.
 */
final class ScheduleController extends Controller
{
    public const MAX_RECIPIENTS = 10;

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::SCHEDULE_EXPORTS), 403);

        $schedule = new Schedule;
        $schedule->forceFill(['organization_id' => (int) $user->organization_id]);
        $this->fill($schedule, $request, $user);

        return back()->with('success', __('csv-import-export::messages.schedule_saved'));
    }

    public function update(Request $request, int $schedule): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::SCHEDULE_EXPORTS), 403);

        $model = Schedule::query()->forOrganization((int) $user->organization_id)->findOrFail($schedule);
        $this->fill($model, $request, $user);

        return back()->with('success', __('csv-import-export::messages.schedule_saved'));
    }

    public function destroy(Request $request, int $schedule): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::SCHEDULE_EXPORTS), 403);

        Schedule::query()->forOrganization((int) $user->organization_id)->findOrFail($schedule)->delete();

        return back()->with('success', __('csv-import-export::messages.schedule_deleted'));
    }

    public function runNow(Request $request, int $schedule): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::SCHEDULE_EXPORTS), 403);

        $model = Schedule::query()->forOrganization((int) $user->organization_id)->findOrFail($schedule);
        Access::authorizeExport($user, $model->entity, Permissions::SCHEDULE_EXPORTS);

        RunScheduledExport::dispatch($model->id);

        return back()->with('success', __('csv-import-export::messages.schedule_started'));
    }

    private function fill(Schedule $schedule, Request $request, User $user): void
    {
        $recipients = $request->input('recipients');
        if (is_string($recipients)) {
            $request->merge(['recipients' => array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $recipients) ?: [])))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'entity' => ['required', 'string', Rule::in(Registry::keys())],
            'format' => ['required', Rule::in(Registry::FORMATS)],
            'frequency' => ['required', Rule::in([Schedule::DAILY, Schedule::WEEKLY])],
            'day_of_week' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:0,6'],
            'time_of_day' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'destination' => ['required', Rule::in([Schedule::EMAIL, Schedule::STORAGE])],
            'recipients' => ['nullable', 'required_if:destination,email', 'array', 'max:'.self::MAX_RECIPIENTS],
            'recipients.*' => ['email:rfc', 'max:255'],
            'disk' => ['nullable', 'required_if:destination,storage', 'string', Rule::in(ScheduleRunner::disks())],
            'path' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ]);

        Access::authorizeExport($user, $validated['entity'], Permissions::SCHEDULE_EXPORTS);

        if (! empty($validated['path']) && ! ScheduleRunner::pathAllowed($validated['path'])) {
            throw ValidationException::withMessages(['path' => __('csv-import-export::messages.bad_path')]);
        }

        $isStorage = $validated['destination'] === Schedule::STORAGE;

        $schedule->fill([
            'created_by' => $user->id,
            'name' => $validated['name'],
            'entity' => $validated['entity'],
            'format' => $validated['format'],
            'frequency' => $validated['frequency'],
            'day_of_week' => $validated['frequency'] === Schedule::WEEKLY ? (int) $validated['day_of_week'] : null,
            'time_of_day' => $validated['time_of_day'],
            'destination' => $validated['destination'],
            'recipients' => $isStorage ? null : array_values(array_unique(array_map('strtolower', $validated['recipients'] ?? []))),
            'disk' => $isStorage ? $validated['disk'] : null,
            'path' => $isStorage ? ($validated['path'] ?? null) : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $schedule->next_run_at = $schedule->is_active ? $schedule->nextRunAfter(now()) : null;
        $schedule->save();
    }
}
