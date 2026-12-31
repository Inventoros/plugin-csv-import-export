<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\Inventory\Supplier;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;

/**
 * Suppliers. A row matches an existing supplier by code when the code column
 * is filled, otherwise by exact name (case-insensitive).
 *
 * Creating needs Create Suppliers, updating needs Edit Suppliers, exporting
 * needs View Suppliers.
 */
final class SuppliersEntity extends Entity
{
    private const COLUMNS = [
        'code', 'name', 'contact_name', 'email', 'phone', 'address', 'city', 'state', 'zip_code',
        'country', 'website', 'payment_terms', 'currency', 'notes', 'is_active',
    ];

    public function key(): string
    {
        return 'suppliers';
    }

    public function fields(): array
    {
        return [
            new Field('code', aliases: ['supplier_code', 'vendor_code', 'reference']),
            new Field('name', required: true, aliases: ['supplier', 'supplier_name', 'vendor', 'vendor_name', 'company']),
            new Field('contact_name', aliases: ['contact', 'contact_person']),
            new Field('email', Field::EMAIL, aliases: ['email_address', 'e_mail']),
            new Field('phone', max: 64, aliases: ['telephone', 'phone_number']),
            new Field('address', max: 1000, aliases: ['street', 'address_line_1', 'street_address']),
            new Field('city', aliases: ['town']),
            new Field('state', aliases: ['province', 'region', 'county']),
            new Field('zip_code', max: 32, aliases: ['zip', 'postal_code', 'postcode']),
            new Field('country'),
            new Field('website', Field::URL, aliases: ['url', 'web']),
            new Field('payment_terms', aliases: ['terms']),
            new Field('currency', Field::CURRENCY),
            new Field('notes', max: 5000, aliases: ['note', 'comments']),
            new Field('is_active', Field::BOOLEAN, aliases: ['active', 'status', 'enabled']),
        ];
    }

    public function mappingRules(): array
    {
        return [['code', 'name']];
    }

    public function canImport(User $user): bool
    {
        return $user->hasAnyPermission(['create_suppliers', 'edit_suppliers']);
    }

    public function canExport(User $user): bool
    {
        return $user->hasPermission('view_suppliers');
    }

    public function plan(array $values, int $line, ImportContext $context): RowPlan
    {
        $plan = new RowPlan;
        $this->parseAll($values, $plan);

        $code = $plan->data['code'] ?? null;
        $name = $plan->data['name'] ?? null;

        if ($code === null && $name === null) {
            return $plan->failed() ? $plan : $plan->error('code', 'Give a code or a name to identify the supplier.');
        }

        $key = $code !== null ? 'code:'.$code : 'name:'.$name;
        if (($first = $context->seen($key, $line)) !== null) {
            return $plan->error($code !== null ? 'code' : 'name', "The same supplier is already on line {$first}.");
        }

        $query = Supplier::withoutGlobalScope(OrganizationScope::class)->where('organization_id', $context->organizationId);
        $matches = $code !== null
            ? (clone $query)->where('code', $code)->limit(2)->get()
            : (clone $query)->whereRaw('lower(name) = ?', [mb_strtolower((string) $name)])->limit(2)->get();

        if ($matches->count() > 1) {
            return $plan->error('name', 'More than one supplier has this name. Add a code column to tell them apart.');
        }

        $existing = $matches->first();
        if ($existing !== null && ($first = $context->seen('supplier:'.$existing->id, $line)) !== null) {
            return $plan->error($code !== null ? 'code' : 'name', "The same supplier is already on line {$first}.");
        }

        if ($existing === null && $code !== null
            && Supplier::withTrashed()->withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $context->organizationId)->where('code', $code)->exists()) {
            return $plan->error('code', 'A deleted supplier still uses this code. Restore it or use another code.');
        }

        if ($plan->failed()) {
            return $plan;
        }

        if ($existing === null) {
            if ($context->mode() === 'update_only') {
                return $plan->error($code !== null ? 'code' : 'name', 'No supplier matches this row, and the import only updates.');
            }
            if (! $context->user->hasPermission('create_suppliers')) {
                return $plan->error(null, 'You do not have permission to create suppliers.');
            }
            $this->requireForCreate($plan);
            $plan->action = RowPlan::CREATE;

            return $plan;
        }

        if ($context->mode() === 'create_only') {
            $plan->action = RowPlan::UNCHANGED;

            return $plan;
        }

        $attributes = $plan->data;
        unset($attributes['code']);
        $plan->target = $existing;
        $plan->action = $this->changes($existing, $attributes) ? RowPlan::UPDATE : RowPlan::UNCHANGED;

        if ($plan->action === RowPlan::UPDATE && ! $context->user->hasPermission('edit_suppliers')) {
            return $plan->error(null, 'You do not have permission to edit suppliers.');
        }

        return $plan;
    }

    public function apply(RowPlan $plan, ImportContext $context): string
    {
        if ($plan->action === RowPlan::CREATE) {
            $supplier = new Supplier;
            $supplier->forceFill(['organization_id' => $context->organizationId]);
            $supplier->fill($plan->data + ['is_active' => true]);
            $supplier->save();

            return 'created';
        }

        if ($plan->action === RowPlan::UPDATE) {
            $plan->target->save();

            return 'updated';
        }

        return 'unchanged';
    }

    public function exportHeaders(): array
    {
        return self::COLUMNS;
    }

    public function exportRows(User $user): iterable
    {
        $query = Supplier::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $user->organization_id)
            ->orderBy('id');

        foreach ($query->lazyById(500) as $supplier) {
            yield array_map(
                fn (string $column) => $column === 'is_active' ? ($supplier->is_active ? 'yes' : 'no') : $supplier->getAttribute($column),
                self::COLUMNS,
            );
        }
    }

    public function sampleRow(): array
    {
        return ['SUP-001', 'Northwind Traders', 'Ana Ruiz', 'orders@northwind.example', '+1 555 0100', '12 Harbour Road', 'Seattle', 'WA', '98101', 'US', 'https://northwind.example', 'Net 30', 'USD', '', 'yes'];
    }
}
