<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Run;
use Inventoros\Plugins\CsvImportExport\Models\RunError;
use Inventoros\Plugins\CsvImportExport\Support\CellSafety;
use Inventoros\Plugins\CsvImportExport\Support\Files;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * File downloads: an export, an import's error report, a sample file.
 * Every download checks the organization and the permissions first; file
 * names are built by the plugin, never taken from user input.
 */
final class DownloadController extends Controller
{
    public function export(Request $request, int $run): BinaryFileResponse
    {
        $user = $request->user();
        $model = Access::run($user, $run);
        abort_if($model->isImport(), 404);
        abort_unless(Access::mayDownload($user, $model), 403);
        abort_unless($model->status === Run::STATUS_COMPLETED && $model->file_path !== null && Files::disk()->exists($model->file_path), 404);

        return response()->download(Files::absolute($model->file_path), Files::exportName($model), [
            'Content-Type' => $model->format === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The row errors of an import as CSV: line, field, problem, then the
     * row's original cells. Cells are neutralised like any export.
     */
    public function errors(Request $request, int $run): StreamedResponse
    {
        $user = $request->user();
        $model = Access::run($user, $run);
        abort_unless($model->isImport(), 404);
        Access::authorizeView($user, $model);

        $headers = $model->headers ?? [];
        $name = 'inventoros-import-'.$model->id.'-errors.csv';

        return response()->streamDownload(function () use ($model, $headers): void {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellSafety::neutraliseRow(array_merge(['line', 'field', 'problem'], $headers)), ',', '"', '');

            RunError::query()
                ->where('run_id', $model->id)
                ->orderBy('row_number')
                ->orderBy('id')
                ->chunk(500, function ($errors) use ($out): void {
                    foreach ($errors as $error) {
                        fputcsv($out, CellSafety::neutraliseRow(array_merge(
                            [(string) $error->row_number, (string) $error->field, $error->message],
                            array_map(fn ($cell) => (string) $cell, (array) $error->values),
                        )), ',', '"', '');
                    }
                });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * A sample file with the columns an entity imports and one example row.
     */
    public function sample(Request $request, string $entity): StreamedResponse
    {
        $user = $request->user();
        abort_unless(array_key_exists($entity, Registry::ENTITIES), 404);
        abort_unless(Permissions::allows($user, Permissions::IMPORT) || Permissions::allows($user, Permissions::EXPORT), 403);

        $definition = Registry::get($entity);

        return response()->streamDownload(function () use ($definition): void {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $definition->exportHeaders(), ',', '"', '');
            fputcsv($out, CellSafety::neutraliseRow($definition->sampleRow()), ',', '"', '');
            fclose($out);
        }, 'inventoros-'.str_replace('_', '-', $entity).'-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
