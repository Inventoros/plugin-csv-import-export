<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Inventoros\Plugins\CsvImportExport\Models\Run;

/**
 * Where the plugin keeps its files: uploads, working copies, exports.
 *
 * Everything lives on the private "local" disk under one folder per
 * organization, never in public storage. Downloads go through the plugin's
 * controllers, which check the organization and the permission first.
 * Uninstalling the plugin deletes the whole folder.
 */
final class Files
{
    public const ROOT = 'plg-csv-import-export';

    /** Largest accepted upload, in kilobytes (Laravel's max rule unit). */
    public const MAX_UPLOAD_KB = 20480;

    /** Largest number of data rows one import may hold. */
    public const MAX_ROWS = 100000;

    public static function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    public static function directory(int $organizationId): string
    {
        return self::ROOT.'/'.$organizationId;
    }

    public static function absolute(string $path): string
    {
        return self::disk()->path($path);
    }

    /** The normalised UTF-8, comma-separated copy every import job reads. */
    public static function workingCopy(Run $run): string
    {
        return self::directory($run->organization_id).'/run-'.$run->id.'-working.csv';
    }

    public static function exportPath(Run $run): string
    {
        return self::directory($run->organization_id).'/export-'.$run->id.'.'.$run->format;
    }

    public static function delete(?string $path): void
    {
        if ($path !== null && $path !== '' && str_starts_with($path, self::ROOT.'/')) {
            self::disk()->delete($path);
        }
    }

    /**
     * The download file name for an export: entity, date and run number,
     * nothing taken from user input.
     */
    public static function exportName(Run $run): string
    {
        return 'inventoros-'.str_replace('_', '-', $run->entity).'-'.$run->created_at->format('Y-m-d').'-'.$run->id.'.'.$run->format;
    }
}
