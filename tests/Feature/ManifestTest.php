<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use App\Services\Plugins\PluginRequirements;
use Inventoros\Plugins\CsvImportExport\CsvImportExportPlugin;
use Inventoros\Plugins\CsvImportExport\Entities\Registry;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

final class ManifestTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/plugin.json'), true);
        $this->assertIsArray($manifest, 'plugin.json must be a JSON object');

        return $manifest;
    }

    public function test_the_folder_is_named_after_the_slug(): void
    {
        $this->assertSame(CsvImportExportPlugin::SLUG, basename(dirname(__DIR__, 2)));
        $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]{0,63}$/', CsvImportExportPlugin::SLUG, 'marketplace slug rule');
    }

    public function test_the_manifest_has_the_required_fields_and_a_semantic_version(): void
    {
        $manifest = $this->manifest();

        foreach (['name', 'description', 'version', 'author', 'requires', 'requires_php', 'main_file'] as $field) {
            $this->assertNotEmpty($manifest[$field] ?? null, "plugin.json needs \"{$field}\"");
        }

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $manifest['version']);
        $this->assertSame('Inventoros\\Plugins\\CsvImportExport', $manifest['inventoros']['namespace']);
        $this->assertSame('plg_csv_import_export_', $manifest['inventoros']['table_prefix']);
    }

    public function test_this_inventoros_meets_the_declared_requirements(): void
    {
        PluginRequirements::assertMet($this->manifest(), 'CSV Import/Export');
        $this->addToAssertionCount(1);
    }

    public function test_the_ui_bundle_is_built(): void
    {
        $ui = $this->manifest()['ui'];
        $dist = dirname(__DIR__, 2).'/dist/';

        $this->assertFileExists($dist.$ui['entry'], 'run: cd ui && npm ci && npm run build');
        foreach ($ui['styles'] as $style) {
            $this->assertFileExists($dist.$style);
        }
    }

    public function test_the_icon_the_manifest_names_ships_with_the_plugin(): void
    {
        $manifest = $this->manifest();
        $root = dirname(__DIR__, 2).'/';

        $this->assertFileExists($root.$manifest['icon']);
        $this->assertFileExists($root.$manifest['icon_png']);
        $this->assertSame([512, 512], array_slice((array) getimagesize($root.$manifest['icon_png']), 0, 2));
    }

    public function test_each_mappable_field_has_a_label(): void
    {
        $locale = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/ui/src/locales/en.json'), true);
        foreach (Registry::keys() as $key) {
            foreach (Registry::get($key)->fields() as $field) {
                $this->assertNotEmpty($locale['fields'][$field->name] ?? null, $key.'.'.$field->name);
            }
        }
    }

    public function test_every_locale_has_the_same_messages_as_english(): void
    {
        $flatten = function (array $tree, string $prefix = '') use (&$flatten): array {
            $keys = [];
            foreach ($tree as $key => $value) {
                $keys = is_array($value)
                    ? array_merge($keys, $flatten($value, $prefix.$key.'.'))
                    : array_merge($keys, [$prefix.$key]);
            }

            return $keys;
        };

        $root = dirname(__DIR__, 2);
        $english = $flatten(json_decode((string) file_get_contents($root.'/ui/src/locales/en.json'), true));
        $englishServer = array_keys(require $root.'/lang/en/messages.php');

        foreach (glob($root.'/ui/src/locales/*.json') as $file) {
            $messages = json_decode((string) file_get_contents($file), true);
            $this->assertIsArray($messages, basename($file).' is valid JSON');
            $this->assertEqualsCanonicalizing($english, $flatten($messages), basename($file).' has the English keys');
            $this->assertStringNotContainsString('—', (string) file_get_contents($file), basename($file).' has no em dash');
        }

        foreach (glob($root.'/lang/*/messages.php') as $file) {
            $this->assertEqualsCanonicalizing($englishServer, array_keys(require $file), $file.' has the English keys');
        }
    }

    public function test_every_table_the_plugin_creates_carries_its_prefix(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
            $this->assertStringContainsString('_plg_csv_import_export_', basename($file), 'migration file names carry the prefix');

            preg_match_all("/Schema::create\\('([^']+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $table) {
                $this->assertStringStartsWith('plg_csv_import_export_', $table);
            }
        }
    }
}
