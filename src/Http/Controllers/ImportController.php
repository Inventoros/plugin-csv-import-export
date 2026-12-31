<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Jobs\ProcessImport;
use Inventoros\Plugins\CsvImportExport\Jobs\ValidateImport;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\RunError;
use Inventoros\Plugins\CsvImportExport\Models\Template;
use Inventoros\Plugins\CsvImportExport\Services\Mapping;
use Inventoros\Plugins\CsvImportExport\Support\FileProblem;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Inventoros\Plugins\CsvImportExport\Support\SpreadsheetReader;

/**
 * The import flow: upload, map and check (dry run), import, or discard.
 */
final class ImportController extends Controller
{
    private const CSV_TYPES = ['text/csv', 'text/plain', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel'];

    private const XLSX_TYPES = ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'];

    public function upload(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'entity' => ['required', 'string', Rule::in(Registry::keys())],
            'file' => ['required', 'file', 'max:'.Files::MAX_UPLOAD_KB, 'extensions:csv,tsv,txt,xlsx'],
            'template_id' => ['nullable', 'integer'],
        ]);

        Access::authorizeImport($user, $validated['entity']);

        $file = $request->file('file');
        $format = $this->format((string) $file->getRealPath(), strtolower((string) $file->getClientOriginalExtension()));

        $directory = Files::directory((int) $user->organization_id);
        $path = $file->storeAs($directory, 'upload-'.Str::uuid()->toString().'.'.$format, 'local');

        try {
            $preview = SpreadsheetReader::preview(Files::absolute($path), $format);
        } catch (FileProblem $e) {
            Files::delete($path);

            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        if ($preview['headers'] === []) {
            Files::delete($path);

            throw ValidationException::withMessages(['file' => __('csv-import-export::messages.no_header')]);
        }

        $entity = Registry::get($validated['entity']);
        $mapping = Mapping::suggest($entity, $preview['headers']);
        $options = array_map(fn (array $values) => $values[0], $entity->options());

        if (! empty($validated['template_id'])) {
            $template = Template::query()->forOrganization((int) $user->organization_id)
                ->where('entity', $validated['entity'])
                ->find($validated['template_id']);
            if ($template !== null) {
                $mapping = Mapping::fromTemplate($template->mapping, $preview['headers']);
                $options = array_merge($options, array_intersect_key((array) $template->options, $options));
            }
        }

        $run = Run::query()->create([
            'organization_id' => (int) $user->organization_id,
            'user_id' => $user->id,
            'direction' => Run::IMPORT,
            'entity' => $validated['entity'],
            'format' => $format,
            'status' => Run::STATUS_UPLOADED,
            'original_name' => mb_substr(basename(str_replace('\\', '/', (string) $file->getClientOriginalName())), 0, 255),
            'file_path' => $path,
            'headers' => $preview['headers'],
            'mapping' => $mapping,
            'options' => $options,
        ]);

        return redirect()->route('plg.csv-import-export.runs.show', ['run' => $run->id]);
    }

    /**
     * Save the mapping and options, then check every row (dry run).
     */
    public function check(Request $request, int $run): RedirectResponse
    {
        $user = $request->user();
        $model = Access::run($user, $run);
        abort_unless($model->isImport(), 404);
        Access::authorizeImport($user, $model->entity);

        if (! in_array($model->status, [Run::STATUS_UPLOADED, Run::STATUS_VALIDATED, Run::STATUS_FAILED], true) || $model->committed_rows > 0) {
            return back()->with('error', __('csv-import-export::messages.already_started'));
        }

        $entity = Registry::get($model->entity);
        $rules = [
            'mapping' => ['present', 'array'],
            'options' => ['nullable', 'array'],
            'template_name' => ['nullable', 'string', 'max:120'],
        ];
        foreach ($entity->options() as $name => $values) {
            $rules['options.'.$name] = ['nullable', Rule::in($values)];
        }
        $validated = $request->validate($rules);

        $headers = $model->headers ?? [];
        $mapping = Mapping::clean($entity, (array) $validated['mapping'], $headers);
        if (($problems = Mapping::problems($entity, $mapping)) !== []) {
            throw ValidationException::withMessages(['mapping' => implode(' ', $problems)]);
        }

        $options = [];
        foreach ($entity->options() as $name => $values) {
            $options[$name] = $validated['options'][$name] ?? $values[0];
        }

        if (! empty($validated['template_name'])) {
            abort_unless(Permissions::allows($user, Permissions::MANAGE_TEMPLATES), 403);
            Template::query()->updateOrCreate(
                ['organization_id' => (int) $user->organization_id, 'entity' => $model->entity, 'name' => $validated['template_name']],
                ['created_by' => $user->id, 'mapping' => Mapping::toTemplate($mapping, $headers), 'options' => $options],
            );
        }

        $model->forceFill([
            'mapping' => $mapping,
            'options' => $options,
            'status' => Run::STATUS_VALIDATING,
            'processed_rows' => 0,
            'message' => null,
        ])->save();

        ValidateImport::dispatch($model->id);

        return redirect()->route('plg.csv-import-export.runs.show', ['run' => $model->id]);
    }

    /**
     * Import a checked file. Only the first request moves the run from
     * "validated" to "queued"; a double click or a second tab does nothing.
     */
    public function commit(Request $request, int $run): RedirectResponse
    {
        $user = $request->user();
        $model = Access::run($user, $run);
        abort_unless($model->isImport(), 404);
        Access::authorizeImport($user, $model->entity);

        $claimed = Run::query()
            ->whereKey($model->id)
            ->where('status', Run::STATUS_VALIDATED)
            ->update(['status' => Run::STATUS_QUEUED, 'user_id' => $user->id, 'message' => null, 'updated_at' => now()]);

        if ($claimed !== 1) {
            return back()->with('error', __('csv-import-export::messages.already_started'));
        }

        ProcessImport::dispatch($model->id);

        return redirect()->route('plg.csv-import-export.runs.show', ['run' => $model->id])
            ->with('success', __('csv-import-export::messages.import_queued'));
    }

    /**
     * Throw away an upload that has not been imported.
     */
    public function discard(Request $request, int $run): RedirectResponse
    {
        $user = $request->user();
        $model = Access::run($user, $run);
        abort_unless($model->isImport(), 404);
        Access::authorizeImport($user, $model->entity);

        if (! in_array($model->status, [Run::STATUS_UPLOADED, Run::STATUS_VALIDATED, Run::STATUS_FAILED], true) || $model->committed_rows > 0) {
            return back()->with('error', __('csv-import-export::messages.cannot_discard'));
        }

        Files::delete($model->file_path);
        Files::delete(Files::workingCopy($model));
        RunError::query()->where('run_id', $model->id)->delete();
        $model->delete();

        return redirect()->route('plg.csv-import-export.index')->with('success', __('csv-import-export::messages.discarded'));
    }

    /**
     * The file format from its content, never from the name alone: a CSV
     * renamed .xlsx (or the reverse) is read as what it is.
     */
    private function format(string $path, string $extension): string
    {
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($path));

        if (in_array($mime, self::XLSX_TYPES, true) && $this->isZip($path)) {
            return 'xlsx';
        }

        if (in_array($mime, self::CSV_TYPES, true) || str_starts_with($mime, 'text/')) {
            return 'csv';
        }

        throw ValidationException::withMessages(['file' => __('csv-import-export::messages.bad_format')]);
    }

    private function isZip(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = (string) fread($handle, 4);
        fclose($handle);

        return $magic === "PK\x03\x04";
    }
}
