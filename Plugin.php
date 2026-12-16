<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Console\PruneCommand;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Console\TickCommand;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\AutoDeploymentController;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\PolicyController;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\SiteBackupController;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\SiteBackupPageController;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Middleware\InjectBackupsPage;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\ServerFeatures\OpenSiteBackups;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

class Plugin extends AbstractPlugin
{
    /**
     * The addresses are built from this path, never looked up by route name: Vito caches its routes, and routes a
     * plugin adds afterwards cannot be found by name there.
     */
    public const string PREFIX = 'api/projects/{project}/servers/{server}/backup-policies';

    protected string $name = 'Backup Policies';

    protected string $description = 'Backups of whole sites, files and databases in one archive, every night, with restore.';

    public const string SITES = 'api/projects/{project}/servers/{server}/site-backups';

    public const string FEATURE = 'site-backups';

    public function boot(): void
    {
        RegisterCommand::make(PruneCommand::class)->register();
        RegisterCommand::make(TickCommand::class)->register();

        // Vito refuses a feature that is registered twice and switches a plugin off whose start fails. With a cached
        // configuration the feature is there already.
        if (config('server.features.'.self::FEATURE) === null) {
            RegisterServerFeature::make(self::FEATURE)->label('Site Backups')->description('Backups of whole sites with their databases, and restore')->register();
            RegisterServerFeatureAction::make(self::FEATURE, 'open')->label('Open')->handler(OpenSiteBackups::class)->register();
        }

        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(self::SITES)->group(function (): void {
            Route::get('/', [SiteBackupController::class, 'index'])->middleware('ability:read');
            Route::get('/retention', [SiteBackupController::class, 'standard'])->middleware('ability:read');
            Route::put('/retention', [SiteBackupController::class, 'standard'])->middleware('ability:write');
            Route::put('/sites/{site}', [SiteBackupController::class, 'configure'])->middleware('ability:write')->whereNumber('site');
            Route::post('/sites/{site}/run', [SiteBackupController::class, 'start'])->middleware('ability:write')->whereNumber('site');
            Route::get('/sites/{site}/runs', [SiteBackupController::class, 'runs'])->middleware('ability:read')->whereNumber('site');
            Route::get('/runs/{run}', [SiteBackupController::class, 'show'])->middleware('ability:read')->whereNumber('run');
            Route::get('/runs/{run}/download', [SiteBackupController::class, 'download'])->middleware('ability:write')->whereNumber('run');
            Route::delete('/runs/{run}', [SiteBackupController::class, 'destroy'])->middleware('ability:write')->whereNumber('run');
            Route::post('/runs/{run}/restore', [SiteBackupController::class, 'restore'])->middleware('ability:write')->whereNumber('run');
            Route::get('/restores/{restore}', [SiteBackupController::class, 'restoreStatus'])->middleware('ability:read')->whereNumber('restore');
        });

        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])
            ->put('api/projects/{project}/servers/{server}/sites/{site}/auto-deployment', [AutoDeploymentController::class, 'update'])
            ->middleware('ability:write')->whereNumber('site');

        Route::middleware(['web', 'auth', 'has-project'])->prefix(SiteBackupPageController::PATH)->group(function (): void {
            Route::get('/', [SiteBackupPageController::class, 'index']);
            Route::post('/servers/{server}/enable', [SiteBackupPageController::class, 'enableServer'])->whereNumber('server');
            Route::post('/retention', [SiteBackupPageController::class, 'standard']);
            Route::post('/sites/{site}/plan', [SiteBackupPageController::class, 'plan'])->whereNumber('site');
            Route::post('/sites/{site}/run', [SiteBackupPageController::class, 'run'])->whereNumber('site');
            Route::post('/runs/{run}/restore', [SiteBackupPageController::class, 'restore'])->whereNumber('run');
            Route::get('/runs/{run}/download', [SiteBackupPageController::class, 'download'])->whereNumber('run');
        });

        // The same middleware and abilities as the endpoints of Vito's own API.
        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(self::PREFIX)->group(function (): void {
            Route::get('/', [PolicyController::class, 'index'])->middleware('ability:read');
            Route::post('/sites/{site}', [PolicyController::class, 'site'])->middleware('ability:write')->whereNumber('site');
            Route::put('/backups/{backup}', [PolicyController::class, 'backup'])->middleware('ability:write')->whereNumber('backup');
            Route::post('/backups/{backup}/run', [PolicyController::class, 'run'])->middleware('ability:write')->whereNumber('backup');
            Route::delete('/backups/{backup}', [PolicyController::class, 'destroy'])->middleware('ability:write')->whereNumber('backup');
            Route::post('/prune', [PolicyController::class, 'prune'])->middleware('ability:write');
        });

        // The script is also loaded on the sign-in page (see InjectBackupsPage), so it is served without a session.
        Route::middleware(['web'])->get(SiteBackupPageController::PATH.'/assets/{stamp}/{file}', [SiteBackupPageController::class, 'file'])
            ->where(['stamp' => '[a-f0-9]{10}', 'file' => '[a-z-]+\.js']);

        app('router')->pushMiddlewareToGroup('web', InjectBackupsPage::class);

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        $register = static function (Schedule $schedule): void {
            // Every hour, off the full hour, when Vito starts its own jobs.
            $schedule->command('backup-policies:prune')->cron('23 * * * *')->withoutOverlapping();
            // Every minute: a round only asks the servers that have a backup running and starts what is due.
            $schedule->command('site-backups:tick')->everyMinute()->withoutOverlapping(10);
        };

        app()->resolved(Schedule::class) ? $register(app(Schedule::class)) : app()->afterResolving(Schedule::class, $register);
    }

    public function install(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function enable(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function uninstall(): void
    {
        app(SchemaManager::class)->uninstall();
    }
}
