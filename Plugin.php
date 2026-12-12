<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Console\PruneCommand;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\PolicyController;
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

    protected string $description = 'Backups of a site in one API call, kept as daily, weekly, monthly and yearly backups.';

    public function boot(): void
    {
        RegisterCommand::make(PruneCommand::class)->register();

        // The same middleware and abilities as the endpoints of Vito's own API.
        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(self::PREFIX)->group(function (): void {
            Route::get('/', [PolicyController::class, 'index'])->middleware('ability:read');
            Route::post('/sites/{site}', [PolicyController::class, 'site'])->middleware('ability:write')->whereNumber('site');
            Route::put('/backups/{backup}', [PolicyController::class, 'backup'])->middleware('ability:write')->whereNumber('backup');
            Route::post('/backups/{backup}/run', [PolicyController::class, 'run'])->middleware('ability:write')->whereNumber('backup');
            Route::post('/prune', [PolicyController::class, 'prune'])->middleware('ability:write');
        });

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        $register = static function (Schedule $schedule): void {
            // Every hour, off the full hour, when Vito starts its own jobs.
            $schedule->command('backup-policies:prune')->cron('23 * * * *')->withoutOverlapping();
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
