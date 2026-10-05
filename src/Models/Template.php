<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved column mapping for one entity: field name => file column header.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $created_by
 * @property string $entity
 * @property string $name
 * @property array<string, string> $mapping
 * @property array<string, mixed>|null $options
 */
final class Template extends Model
{
    protected $table = 'plg_csv_import_export_templates';

    protected $fillable = ['organization_id', 'created_by', 'entity', 'name', 'mapping', 'options'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'created_by' => 'integer',
            'mapping' => 'array',
            'options' => 'array',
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
}
