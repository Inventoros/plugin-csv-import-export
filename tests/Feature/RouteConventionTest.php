<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport\Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\CsvImportExport\CsvImportExportPlugin;
use Inventoros\Plugins\CsvImportExport\Tests\TestCase;

/**
 * Every route the plugin adds lives in its own namespace, which core never
 * uses: names plg.{slug}.*, URIs under /p/{slug}/, /api/v1/plugins/{slug}/
 * or /webhooks/plugins/{slug}/. Core refuses to activate a plugin whose
 * routes collide with the application's, so this is what keeps it
 * installable next to any core version and any other plugin.
 */
final class RouteConventionTest extends TestCase
{
    /**
     * @return array<string, RoutingRoute> name => route
     */
    private function pluginRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $controller = (string) ($route->getAction('controller') ?? '');

            if (str_starts_with($name, 'plg.'.CsvImportExportPlugin::SLUG.'.')
                || str_starts_with($controller, 'Inventoros\\Plugins\\CsvImportExport\\')) {
                $routes[$name] = $route;
            }
        }

        ksort($routes);

        return $routes;
    }

    public function test_the_plugin_registers_exactly_these_routes(): void
    {
        $uris = array_map(
            fn (RoutingRoute $route) => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri(),
            $this->pluginRoutes(),
        );

        $this->assertSame([
        'plg.csv-import-export.exports.store' => 'POST p/csv-import-export/actions/exports',
        'plg.csv-import-export.files.errors' => 'GET p/csv-import-export/files/runs/{run}/errors',
        'plg.csv-import-export.files.export' => 'GET p/csv-import-export/files/runs/{run}/export',
        'plg.csv-import-export.files.sample' => 'GET p/csv-import-export/files/samples/{entity}',
        'plg.csv-import-export.imports.upload' => 'POST p/csv-import-export/actions/imports',
        'plg.csv-import-export.index' => 'GET p/csv-import-export',
        'plg.csv-import-export.runs.check' => 'POST p/csv-import-export/actions/runs/{run}/check',
        'plg.csv-import-export.runs.commit' => 'POST p/csv-import-export/actions/runs/{run}/commit',
        'plg.csv-import-export.runs.discard' => 'DELETE p/csv-import-export/actions/runs/{run}',
        'plg.csv-import-export.runs.show' => 'GET p/csv-import-export/runs/{run}',
        'plg.csv-import-export.schedules' => 'GET p/csv-import-export/schedules',
        'plg.csv-import-export.schedules.destroy' => 'DELETE p/csv-import-export/actions/schedules/{schedule}',
        'plg.csv-import-export.schedules.run' => 'POST p/csv-import-export/actions/schedules/{schedule}/run',
        'plg.csv-import-export.schedules.store' => 'POST p/csv-import-export/actions/schedules',
        'plg.csv-import-export.schedules.update' => 'PUT p/csv-import-export/actions/schedules/{schedule}',
        'plg.csv-import-export.templates' => 'GET p/csv-import-export/templates',
        'plg.csv-import-export.templates.destroy' => 'DELETE p/csv-import-export/actions/templates/{template}',
        'plg.csv-import-export.templates.store' => 'POST p/csv-import-export/actions/templates',
        'plg.csv-import-export.templates.update' => 'PUT p/csv-import-export/actions/templates/{template}',
        ], $uris);
    }

    public function test_every_plugin_route_is_named_and_placed_in_the_plugin_namespace(): void
    {
        $slug = CsvImportExportPlugin::SLUG;
        $namespaces = ["p/{$slug}/", "api/v1/plugins/{$slug}/", "webhooks/plugins/{$slug}/"];

        $this->assertNotEmpty($this->pluginRoutes());

        foreach ($this->pluginRoutes() as $name => $route) {
            $this->assertStringStartsWith("plg.{$slug}.", $name, 'route names are plg.{slug}.*');

            $uri = trim($route->uri(), '/').'/';
            $this->assertTrue(
                collect($namespaces)->contains(fn (string $prefix) => str_starts_with($uri, $prefix)),
                "/{$route->uri()} must sit under /p/{$slug}/, /api/v1/plugins/{$slug}/ or /webhooks/plugins/{$slug}/",
            );
        }
    }

    public function test_nothing_is_left_at_the_old_unprefixed_uris(): void
    {
        $this->actingAs($this->admin)->get('/'.CsvImportExportPlugin::SLUG)->assertNotFound();

        foreach (array_keys($this->pluginRoutes()) as $name) {
            $this->assertFalse(Route::has(substr($name, strlen('plg.'))), "the old route name {$name} without plg. is gone");
        }
    }

    public function test_the_menu_items_carry_translation_keys_every_locale_defines(): void
    {
        $prefix = 'plugins.'.CsvImportExportPlugin::SLUG.'.';

        $items = collect($this->actingAs($this->admin)->get(route('dashboard'))->viewData('page')['props']['pluginMenuItems'])
            ->filter(fn (array $item) => str_starts_with((string) ($item['route'] ?? ''), 'plg.'.CsvImportExportPlugin::SLUG.'.'))
            ->values();

        $this->assertNotEmpty($items, 'the plugin adds a menu item');

        foreach (glob(dirname(__DIR__, 2).'/ui/src/locales/*.json') as $file) {
            $messages = json_decode((string) file_get_contents($file), true);

            foreach ($items as $item) {
                $this->assertStringStartsWith($prefix, (string) ($item['label_key'] ?? ''), "{$item['label']} has a label_key under {$prefix}");
                $this->assertIsString(
                    data_get($messages, substr($item['label_key'], strlen($prefix))),
                    "{$item['label_key']} is missing from ".basename($file),
                );
            }
        }
    }
}
