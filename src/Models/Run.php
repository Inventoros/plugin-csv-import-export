<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One import or export, with its file, mapping, progress and counts.
 *
 * Import lifecycle: uploaded, validating, validated, queued, importing, then
 * completed or failed. Export lifecycle: queued, exporting, then completed or
 * failed.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property int|null $schedule_id
 * @property string $direction
 * @property string $entity
 * @property string $format
 * @property string $status
 * @property string|null $original_name
 * @property string|null $file_path
 * @property array<int, string>|null $headers
 * @property array<string, int>|null $mapping
 * @property array<string, mixed>|null $options
 * @property int $total_rows
 * @property int $processed_rows
 * @property int $committed_rows
 * @property int $created_count
 * @property int $updated_count
 * @property int $unchanged_count
 * @property int $held_count
 * @property int $error_count
 * @property string|null $message
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Run extends Model
{
    public const IMPORT = 'import';

    public const EXPORT = 'export';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_VALIDATING = 'validating';

    public const STATUS_VALIDATED = 'validated';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_IMPORTING = 'importing';

    public const STATUS_EXPORTING = 'exporting';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** Statuses in which a worker is (or will be) busy with the run. */
    public const ACTIVE = [self::STATUS_VALIDATING, self::STATUS_QUEUED, self::STATUS_IMPORTING, self::STATUS_EXPORTING];

    protected $table = 'plg_csv_import_export_runs';

    protected $fillable = [
        'organization_id', 'user_id', 'schedule_id', 'direction', 'entity', 'format', 'status',
        'original_name', 'file_path', 'headers', 'mapping', 'options',
        'total_rows', 'processed_rows', 'committed_rows',
        'created_count', 'updated_count', 'unchanged_count', 'held_count', 'error_count',
        'message', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'user_id' => 'integer',
            'schedule_id' => 'integer',
            'headers' => 'array',
            'mapping' => 'array',
            'options' => 'array',
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'committed_rows' => 'integer',
            'created_count' => 'integer',
            'updated_count' => 'integer',
            'unchanged_count' => 'integer',
            'held_count' => 'integer',
            'error_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function errors(): HasMany
    {
        return $this->hasMany(RunError::class);
    }

    public function isImport(): bool
    {
        return $this->direction === self::IMPORT;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return ($this->options ?? [])[$key] ?? $default;
    }
}
