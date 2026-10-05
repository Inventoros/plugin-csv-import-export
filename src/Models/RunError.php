<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One problem with one row of an import file.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $run_id
 * @property string $phase validation|import
 * @property int $row_number line number in the file, the header being line 1
 * @property string|null $field
 * @property string $message
 * @property array<int, string|null>|null $values
 */
final class RunError extends Model
{
    public const UPDATED_AT = null;

    public const PHASE_VALIDATION = 'validation';

    public const PHASE_IMPORT = 'import';

    protected $table = 'plg_csv_import_export_run_errors';

    protected $fillable = ['organization_id', 'run_id', 'phase', 'row_number', 'field', 'message', 'values'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'run_id' => 'integer',
            'row_number' => 'integer',
            'values' => 'array',
        ];
    }
}
