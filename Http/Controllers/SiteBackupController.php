<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Download;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Manager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The backups the plugin takes itself, over the API: one archive per site with its files and its databases.
 */
class SiteBackupController extends Controller
{
    public function index(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('view', [$server]);

        $plans = SitePlan::query()->where('server_id', $server->id)->get()->keyBy('site_id');
        $runs = SiteRun::query()->where('server_id', $server->id)->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('site_id');

        return response()->json(['data' => Site::query()->where('server_id', $server->id)->orderBy('domain')->get()->map(fn (Site $site): array => [
            'site' => $site->id,
            'domain' => $site->domain,
            'plan' => ($plan = $plans->get($site->id)) ? self::plan($plan) : null,
            'backups' => ($list = $runs->get($site->id, collect()))->where('status', SiteRun::CREATED)->count(),
            'last' => $list->first() ? self::run($list->first()) : null,
            'last_good' => ($good = $list->firstWhere('status', SiteRun::CREATED)) ? self::run($good) : null,
        ])->values()]);
    }

    /**
     * Have a site backed up by the plugin, or change how. With `run` the first backup is put in line at once.
     */
    public function configure(Request $request, Manager $manager, Project $project, Server $server, Site $site): JsonResponse
    {
        $this->site($project, $server, $site);
        $this->authorize('update', [$site, $server]);

        $plan = $manager->plan($site, $request->all(), (bool) $request->user()?->isAdmin());
        $run = $request->boolean('run') ? $manager->queue($site) : null;

        return response()->json(['site' => $site->id, 'domain' => $site->domain, 'plan' => self::plan($plan), 'run' => $run ? self::run($run) : null]);
    }

    /**
     * How long the backups of all sites are kept that have no numbers of their own. Holds for the whole Vito, so only
     * its admins change it.
     */
    public function standard(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('view', [$server]);

        if ($request->isMethod('put')) {
            abort_unless((bool) $request->user()?->isAdmin(), 403);
            SiteSettings::keep(array_filter($request->validate(Retention::rules()), fn (mixed $value): bool => $value !== null));
        }

        return response()->json([...$numbers = SiteSettings::retention(), 'keeps' => Retention::describe(...$numbers)]);
    }

    public function start(Manager $manager, Project $project, Server $server, Site $site): JsonResponse
    {
        $this->site($project, $server, $site);
        $this->authorize('update', [$site, $server]);
        abort_unless(SitePlan::query()->where('site_id', $site->id)->exists(), 422, 'The site has no backup plan yet. Set one with PUT sites/{site} first.');

        $run = $manager->queue($site);
        $manager->startWaiting();

        return response()->json(self::run($run->refresh()));
    }

    public function runs(Project $project, Server $server, Site $site): JsonResponse
    {
        $this->site($project, $server, $site);
        $this->authorize('view', [$site, $server]);

        return response()->json(['data' => SiteRun::query()->where('site_id', $site->id)->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->map(fn (SiteRun $run): array => self::run($run))->values()]);
    }

    public function show(Project $project, Server $server, int $run): JsonResponse
    {
        $run = $this->findRun($project, $server, $run);
        $this->authorize('view', [$server]);

        return response()->json([...self::run($run), 'log' => $run->log]);
    }

    /**
     * A signed link to download the archive straight from the storage, good for an hour.
     */
    public function download(Project $project, Server $server, int $run): JsonResponse
    {
        $run = $this->findRun($project, $server, $run);
        $this->authorize('update', [$server]);

        $url = Download::url($run);
        abort_if($url === null, 422, 'This backup has no archive in a storage that hands out links.');

        return response()->json(['id' => $run->id, 'url' => $url, 'file' => basename((string) $run->path), 'size' => $run->size, 'expires_at' => now()->addMinutes(Download::MINUTES)->toIso8601String()]);
    }

    /**
     * Put a backup back. The domain of the site has to be sent as `confirm`: a restore replaces what is there.
     */
    public function restore(Request $request, Manager $manager, Project $project, Server $server, int $run): JsonResponse
    {
        $run = $this->findRun($project, $server, $run);
        abort_if($run->site === null, 404, 'The site of this backup no longer exists.');
        $this->authorize('update', [$run->site, $server]);
        abort_unless($request->input('confirm') === $run->domain, 422, "Send the domain of the site ({$run->domain}) as \"confirm\": a restore replaces what is there now.");

        $restore = $manager->restore($run, (string) $request->input('what', 'all'), $request->boolean('safety_backup', true));
        $manager->startWaiting();

        return response()->json(self::restoreData($restore->refresh()));
    }

    public function restoreStatus(Project $project, Server $server, int $restore): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('view', [$server]);

        $restore = SiteRestore::query()->where('server_id', $server->id)->findOrFail($restore);

        return response()->json([...self::restoreData($restore), 'log' => $restore->log]);
    }

    public function destroy(Manager $manager, Project $project, Server $server, int $run): JsonResponse
    {
        $run = $this->findRun($project, $server, $run);
        $this->authorize('update', [$server]);
        abort_if($run->status === SiteRun::RUNNING, 409, 'The backup is being taken.');

        $manager->delete($run);

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function plan(SitePlan $plan): array
    {
        return [
            'enabled' => $plan->enabled,
            'storage' => $plan->storage_id,
            'databases' => $plan->databases,
            'excludes' => $plan->excludes ?? [],
            'mode' => $plan->modeOrAuto(),
            'paths' => $plan->paths ?? [],
            'keeps' => $plan->describe(),
            'own_retention' => $plan->own_retention,
            ...$plan->retention(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(SiteRun $run): array
    {
        return [
            'id' => $run->id,
            'site' => $run->site_id,
            'domain' => $run->domain,
            'status' => $run->status,
            'trigger' => $run->trigger,
            'path' => $run->path,
            'size' => $run->size,
            'files' => $run->files,
            // What the backup holds, as the server found it out: wordpress, laravel, docker, site or custom.
            'mode' => $run->mode,
            'databases' => $run->databases ?? [],
            'message' => $run->message,
            'created_at' => $run->created_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function restoreData(SiteRestore $restore): array
    {
        return [
            'id' => $restore->id,
            'backup' => $restore->run_id,
            'site' => $restore->site_id,
            'what' => $restore->what,
            'status' => $restore->status,
            'safety_backup' => $restore->safety_run_id,
            'message' => $restore->message,
            'started_at' => $restore->started_at?->toIso8601String(),
            'finished_at' => $restore->finished_at?->toIso8601String(),
        ];
    }

    private function findRun(Project $project, Server $server, int $run): SiteRun
    {
        $this->prepare($project, $server);

        return SiteRun::query()->where('server_id', $server->id)->with(['site', 'server', 'storage'])->findOrFail($run);
    }

    private function site(Project $project, Server $server, Site $site): void
    {
        $this->prepare($project, $server);
        abort_unless($site->server_id === $server->id, 404, 'Site not found in server');
    }

    private function prepare(Project $project, Server $server): void
    {
        abort_unless($project->id === $server->project_id, 404, 'Server not found in project');

        app(SchemaManager::class)->ensureInstalled();
    }
}
