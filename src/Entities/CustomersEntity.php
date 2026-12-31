<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Entities;

use App\Models\Customer;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;

/**
 * Customers. A row matches an existing customer by code when the code column
 * is filled, otherwise by email address.
 *
 * Creating needs Create Customers, updating needs Edit Customers, exporting
 * needs View Customers. Saving goes through the Customer model, so the core
 * customer_created and customer_updated hooks (and outbound webhooks) fire.
 */
final class CustomersEntity extends Entity
{
    private const COLUMNS = [
        'code', 'name', 'company_name', 'contact_name', 'email', 'phone',
        'billing_address', 'billing_city', 'billing_state', 'billing_zip_code', 'billing_country',
        'shipping_address', 'shipping_city', 'shipping_state', 'shipping_zip_code', 'shipping_country',
        'tax_id', 'payment_terms', 'credit_limit', 'currency', 'notes', 'is_active',
    ];

    public function key(): string
    {
        return 'customers';
    }

    public function fields(): array
    {
        return [
            new Field('code', aliases: ['customer_code', 'account', 'account_number', 'reference']),
            new Field('name', required: true, aliases: ['customer', 'customer_name', 'full_name']),
            new Field('company_name', aliases: ['company', 'business', 'organisation', 'organization']),
            new Field('contact_name', aliases: ['contact', 'contact_person']),
            new Field('email', Field::EMAIL, aliases: ['email_address', 'e_mail']),
            new Field('phone', max: 64, aliases: ['telephone', 'phone_number', 'mobile']),
            new Field('billing_address', max: 1000, aliases: ['address', 'street', 'billing_street']),
            new Field('billing_city', aliases: ['city']),
            new Field('billing_state', aliases: ['state', 'province', 'billing_province']),
            new Field('billing_zip_code', max: 32, aliases: ['zip', 'zip_code', 'postal_code', 'postcode', 'billing_postal_code']),
            new Field('billing_country', aliases: ['country']),
            new Field('shipping_address', max: 1000, aliases: ['shipping_street']),
            new Field('shipping_city'),
            new Field('shipping_state', aliases: ['shipping_province']),
            new Field('shipping_zip_code', max: 32, aliases: ['shipping_zip', 'shipping_postal_code']),
            new Field('shipping_country'),
            new Field('tax_id', max: 64, aliases: ['vat', 'vat_number', 'tax_number', 'gst', 'ein']),
            new Field('payment_terms', aliases: ['terms']),
            new Field('credit_limit', Field::DECIMAL, min: 0, maxAmount: 9999999999.99),
            new Field('currency', Field::CURRENCY),
            new Field('notes', max: 5000, aliases: ['note', 'comments']),
            new Field('is_active', Field::BOOLEAN, aliases: ['active', 'status', 'enabled']),
        ];
    }

    public function mappingRules(): array
    {
        return [['code', 'email']];
    }

    public function canImport(User $user): bool
    {
        return $user->hasAnyPermission(['create_customers', 'edit_customers']);
    }

    public function canExport(User $user): bool
    {
        return $user->hasPermission('view_customers');
    }

    public function plan(array $values, int $line, ImportContext $context): RowPlan
    {
        $plan = new RowPlan;
        $this->parseAll($values, $plan);

        $code = $plan->data['code'] ?? null;
        $email = $plan->data['email'] ?? null;

        if ($code === null && $email === null) {
            return $plan->failed() ? $plan : $plan->error('code', 'Give a code or an email address to identify the customer.');
        }

        $key = $code !== null ? 'code:'.$code : 'email:'.$email;
        if (($first = $context->seen($key, $line)) !== null) {
            return $plan->error($code !== null ? 'code' : 'email', "The same customer is already on line {$first}.");
        }

        $query = Customer::withoutGlobalScope(OrganizationScope::class)->where('organization_id', $context->organizationId);
        $matches = $code !== null
            ? (clone $query)->where('code', $code)->limit(2)->get()
            : (clone $query)->whereRaw('lower(email) = ?', [$email])->limit(2)->get();

        if ($matches->count() > 1) {
            return $plan->error('email', 'More than one customer has this email address. Add a code column to tell them apart.');
        }

        $existing = $matches->first();
        if ($existing !== null && ($first = $context->seen('customer:'.$existing->id, $line)) !== null) {
            return $plan->error($code !== null ? 'code' : 'email', "The same customer is already on line {$first}.");
        }

        if ($existing === null && $code !== null
            && Customer::withTrashed()->withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $context->organizationId)->where('code', $code)->exists()) {
            return $plan->error('code', 'A deleted customer still uses this code. Restore it or use another code.');
        }

        if ($plan->failed()) {
            return $plan;
        }

        if ($existing === null) {
            if ($context->mode() === 'update_only') {
                return $plan->error($code !== null ? 'code' : 'email', 'No customer matches this row, and the import only updates.');
            }
            if (! $context->user->hasPermission('create_customers')) {
                return $plan->error(null, 'You do not have permission to create customers.');
            }
            $this->requireForCreate($plan);
            $plan->action = RowPlan::CREATE;

            return $plan;
        }

        if ($context->mode() === 'create_only') {
            return $plan;
        }

        $attributes = $plan->data;
        unset($attributes['code']);
        $plan->target = $existing;
        $plan->action = $this->changes($existing, $attributes) ? RowPlan::UPDATE : RowPlan::UNCHANGED;

        if ($plan->action === RowPlan::UPDATE && ! $context->user->hasPermission('edit_customers')) {
            return $plan->error(null, 'You do not have permission to edit customers.');
        }

        return $plan;
    }

    public function apply(RowPlan $plan, ImportContext $context): string
    {
        if ($plan->action === RowPlan::CREATE) {
            $customer = new Customer;
            $customer->forceFill(['organization_id' => $context->organizationId]);
            $customer->fill($plan->data + ['is_active' => true]);
            $customer->save();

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
        $query = Customer::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $user->organization_id)
            ->orderBy('id');

        foreach ($query->lazyById(500) as $customer) {
            yield array_map(fn (string $column) => match ($column) {
                'is_active' => $customer->is_active ? 'yes' : 'no',
                'credit_limit' => $customer->credit_limit === null ? '' : (string) $customer->credit_limit,
                default => $customer->getAttribute($column),
            }, self::COLUMNS);
        }
    }

    public function sampleRow(): array
    {
        return ['CUST-001', 'Jane Smith', 'Smith Hardware', 'Jane Smith', 'jane@smithhardware.example', '+1 555 0142', '400 Main Street', 'Portland', 'OR', '97201', 'US', '', '', '', '', '', '', 'Net 15', '5000.00', 'USD', '', 'yes'];
    }
}
