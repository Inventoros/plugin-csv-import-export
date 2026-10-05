<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CsvImportExport;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\CsvImportExport\Console\PruneCommand;
use Inventoros\Plugins\CsvImportExport\Console\RunSchedulesCommand;
use Inventoros\Plugins\CsvImportExport\Http\Controllers\DownloadController;
use Inventoros\Plugins\CsvImportExport\Http\Controllers\ExportController;
use Inventoros\Plugins\CsvImportExport\Http\Controllers\ImportController;
use Inventoros\Plugins\CsvImportExport\Http\Controllers\PageProps;
use Inventoros\Plugins\CsvImportExport\Http\Controllers\ScheduleController;
use Inventoros\Plugins\CsvImportExport\Http\Controllers\TemplateController;
use Inventoros\Plugins\CsvImportExport\Support\Permissions;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 */
final class CsvImportExportPlugin
{
    public const SLUG = 'csv-import-export';

    /**
     * Prefix of every route name the plugin registers (core never uses plg.*).
     */
    public const ROUTE = 'plg.'.self::SLUG.'.';

    /**
     * URI of the plugin's pages and web routes (core never uses /p/).
     */
    public const URI = 'p/'.self::SLUG;

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $manifest,
        private readonly string $path,
    ) {}

    public function register(): void
    {
        $this->registerTranslations();
        $this->registerPermissions();
        $this->registerRoutes();
        $this->registerPages();
        $this->registerNavigation();
        $this->registerCommands();
        $this->registerSchedule();
    }

    /**
     * Server-side strings (flash messages, email) live in
     * lang/{locale}/messages.php and are read as __('csv-import-export::messages.key').
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    /**
     * Plugin permissions, when the running Inventoros can register them.
     * Older cores fall back to Import Data and Export Data (see Permissions).
     */
    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'CSV Import/Export');
        }
    }

    /**
     * Writes live under /p/csv-import-export/actions and file downloads under
     * /p/csv-import-export/files, so they never share a URI with a page. Every
     * route is in the `web` group (session, CSRF, two-factor, locale) behind
     * sign-in, and each controller checks its permissions itself.
     */
    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'throttle:60,1'])
            ->prefix(self::URI.'/actions')
            ->name(self::ROUTE)
            ->group(function (): void {
                Route::post('imports', [ImportController::class, 'upload'])->name('imports.upload');
                Route::post('runs/{run}/check', [ImportController::class, 'check'])->whereNumber('run')->name('runs.check');
                Route::post('runs/{run}/commit', [ImportController::class, 'commit'])->whereNumber('run')->name('runs.commit');
                Route::delete('runs/{run}', [ImportController::class, 'discard'])->whereNumber('run')->name('runs.discard');
                Route::post('exports', [ExportController::class, 'store'])->name('exports.store');
                Route::post('templates', [TemplateController::class, 'store'])->name('templates.store');
                Route::put('templates/{template}', [TemplateController::class, 'update'])->whereNumber('template')->name('templates.update');
                Route::delete('templates/{template}', [TemplateController::class, 'destroy'])->whereNumber('template')->name('templates.destroy');
                Route::post('schedules', [ScheduleController::class, 'store'])->name('schedules.store');
                Route::put('schedules/{schedule}', [ScheduleController::class, 'update'])->whereNumber('schedule')->name('schedules.update');
                Route::delete('schedules/{schedule}', [ScheduleController::class, 'destroy'])->whereNumber('schedule')->name('schedules.destroy');
                Route::post('schedules/{schedule}/run', [ScheduleController::class, 'runNow'])->whereNumber('schedule')->name('schedules.run');
            });

        Route::middleware(['web', 'auth', 'throttle:60,1'])
            ->prefix(self::URI.'/files')
            ->name(self::ROUTE.'files.')
            ->group(function (): void {
                Route::get('runs/{run}/export', [DownloadController::class, 'export'])->whereNumber('run')->name('export');
                Route::get('runs/{run}/errors', [DownloadController::class, 'errors'])->whereNumber('run')->name('errors');
                Route::get('samples/{entity}', [DownloadController::class, 'sample'])->where('entity', '[a-z_]+')->name('sample');
            });
    }

    private function registerPages(): void
    {
        $either = [Permissions::import(), Permissions::export()];

        register_page(self::ROUTE.'index', 'Plugin::'.self::SLUG.'/Index', [
            'uri' => self::URI,
            'title' => 'CSV Import/Export',
            'permission' => $either,
            'props' => fn ($request, $user) => PageProps::index($request, $user),
        ]);

        register_page(self::ROUTE.'runs.show', 'Plugin::'.self::SLUG.'/Run', [
            'uri' => self::URI.'/runs/{run}',
            'title' => 'CSV Import/Export',
            'permission' => $either,
            'props' => fn ($request, $user) => PageProps::run($request, $user),
        ]);

        register_page(self::ROUTE.'templates', 'Plugin::'.self::SLUG.'/Templates', [
            'uri' => self::URI.'/templates',
            'title' => 'Mapping templates',
            'permission' => Permissions::manageTemplates(),
            'props' => fn ($request, $user) => PageProps::templates($user),
        ]);

        register_page(self::ROUTE.'schedules', 'Plugin::'.self::SLUG.'/Schedules', [
            'uri' => self::URI.'/schedules',
            'title' => 'Scheduled exports',
            'permission' => Permissions::scheduleExports(),
            'props' => fn ($request, $user) => PageProps::schedules($user),
        ]);
    }

    private function registerNavigation(): void
    {
        register_menu_item([
            'label' => 'CSV Import/Export',
            'label_key' => 'plugins.'.self::SLUG.'.nav.title',
            'route' => self::ROUTE.'index',
            'permission' => [Permissions::import(), Permissions::export()],
            'position' => 850,
        ]);
    }

    private function registerCommands(): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands(self::commands());
        });
    }

    /**
     * @return array<int, class-string>
     */
    public static function commands(): array
    {
        return [RunSchedulesCommand::class, PruneCommand::class];
    }

    /**
     * Scheduled work runs from the core scheduler (cron on cPanel, the
     * scheduler container in Docker).
     */
    private function registerSchedule(): void
    {
        $define = static function (Schedule $schedule): void {
            $schedule->command('csv-import-export:run-schedules')
                ->everyFiveMinutes()
                ->withoutOverlapping();

            $schedule->command('csv-import-export:prune')
                ->dailyAt('03:40')
                ->withoutOverlapping();
        };

        if (app()->resolved(Schedule::class)) {
            $define(app(Schedule::class));

            return;
        }

        app()->afterResolving(Schedule::class, $define);
    }
}
