<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Models;

use App\Models\Auth\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A recurring export, mailed to recipients or written to a filesystem disk.
 *
 * The time of day is in the organization's timezone; next_run_at is stored
 * in UTC.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $created_by
 * @property string $name
 * @property string $entity
 * @property string $format
 * @property string $frequency daily|weekly
 * @property int|null $day_of_week 0 (Sunday) to 6, weekly only
 * @property string $time_of_day HH:MM
 * @property string $destination email|storage
 * @property array<int, string>|null $recipients
 * @property string|null $disk
 * @property string|null $path
 * @property bool $is_active
 * @property Carbon|null $next_run_at
 * @property Carbon|null $last_run_at
 * @property string|null $last_status
 * @property string|null $last_message
 */
final class Schedule extends Model
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const EMAIL = 'email';

    public const STORAGE = 'storage';

    protected $table = 'plg_csv_import_export_schedules';

    protected $fillable = [
        'organization_id', 'created_by', 'name', 'entity', 'format', 'frequency', 'day_of_week',
        'time_of_day', 'destination', 'recipients', 'disk', 'path', 'is_active',
        'next_run_at', 'last_run_at', 'last_status', 'last_message',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'created_by' => 'integer',
            'day_of_week' => 'integer',
            'recipients' => 'array',
            'is_active' => 'boolean',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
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

    /**
     * The next time this schedule is due, strictly after $after, in UTC.
     */
    public function nextRunAfter(\DateTimeInterface $after): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->time_of_day.':0'));

        $local = CarbonImmutable::instance($after)->setTimezone($this->timezone());
        $candidate = $local->setTime($hour, $minute);

        if ($this->frequency === self::WEEKLY) {
            $day = (int) ($this->day_of_week ?? 1);
            $candidate = $local->addDays(($day - $local->dayOfWeek + 7) % 7)->setTime($hour, $minute);
            if ($candidate->lessThanOrEqualTo($local)) {
                $candidate = $candidate->addWeek()->setTime($hour, $minute);
            }
        } elseif ($candidate->lessThanOrEqualTo($local)) {
            $candidate = $local->addDay()->setTime($hour, $minute);
        }

        return $candidate->setTimezone('UTC');
    }

    private function timezone(): string
    {
        $timezone = (string) (Organization::query()->whereKey($this->organization_id)->value('timezone') ?: 'UTC');

        return in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : 'UTC';
    }
}
