<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Jobs\RunExport;
use Inventoros\Plugins\CsvImportExport\Models\Run;

/**
 * Starts an export. The file is written by a queued job; the run page shows
 * its progress and the download link.
 */
final class ExportController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'entity' => ['required', 'string', Rule::in(Registry::keys())],
            'format' => ['required', 'string', Rule::in(Registry::FORMATS)],
        ]);

        Access::authorizeExport($user, $validated['entity']);

        $run = Run::query()->create([
            'organization_id' => (int) $user->organization_id,
            'user_id' => $user->id,
            'direction' => Run::EXPORT,
            'entity' => $validated['entity'],
            'format' => $validated['format'],
            'status' => Run::STATUS_QUEUED,
        ]);

        RunExport::dispatch($run->id);

        return redirect()->route('plg.csv-import-export.runs.show', ['run' => $run->id]);
    }
}
