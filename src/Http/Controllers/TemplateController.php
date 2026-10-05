<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Models\Template;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;

/**
 * Mapping templates: field name => column header, per organization.
 */
final class TemplateController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE_TEMPLATES), 403);

        $validated = $this->validated($request, null);

        Template::query()->create([
            'organization_id' => (int) $user->organization_id,
            'created_by' => $user->id,
            'entity' => $validated['entity'],
            'name' => $validated['name'],
            'mapping' => $validated['mapping'],
            'options' => $validated['options'],
        ]);

        return back()->with('success', __('csv-import-export::messages.template_saved'));
    }

    public function update(Request $request, int $template): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE_TEMPLATES), 403);

        $model = Template::query()->forOrganization((int) $user->organization_id)->findOrFail($template);
        $validated = $this->validated($request, $model);

        $model->update([
            'name' => $validated['name'],
            'mapping' => $validated['mapping'],
            'options' => $validated['options'],
        ]);

        return back()->with('success', __('csv-import-export::messages.template_saved'));
    }

    public function destroy(Request $request, int $template): RedirectResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE_TEMPLATES), 403);

        Template::query()->forOrganization((int) $user->organization_id)->findOrFail($template)->delete();

        return back()->with('success', __('csv-import-export::messages.template_deleted'));
    }

    /**
     * @return array{entity: string, name: string, mapping: array<string, string>, options: array<string, string>}
     */
    private function validated(Request $request, ?Template $existing): array
    {
        $entityKey = $existing?->entity ?? (string) $request->input('entity');
        $organizationId = (int) $request->user()->organization_id;

        $validated = $request->validate([
            'entity' => $existing ? ['nullable'] : ['required', 'string', Rule::in(Registry::keys())],
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('plg_csv_import_export_templates', 'name')
                    ->where('organization_id', $organizationId)
                    ->where('entity', $entityKey)
                    ->ignore($existing?->id),
            ],
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:255'],
            'options' => ['nullable', 'array'],
        ]);

        $entity = Registry::get($entityKey);
        $fields = array_map(fn ($field) => $field->name, $entity->fields());

        $mapping = [];
        foreach ((array) $validated['mapping'] as $field => $header) {
            if (in_array($field, $fields, true) && is_string($header) && trim($header) !== '') {
                $mapping[$field] = trim($header);
            }
        }

        $options = [];
        foreach ($entity->options() as $name => $values) {
            $value = $validated['options'][$name] ?? null;
            $options[$name] = in_array($value, $values, true) ? $value : $values[0];
        }

        return ['entity' => $entityKey, 'name' => $validated['name'], 'mapping' => $mapping, 'options' => $options];
    }
}
