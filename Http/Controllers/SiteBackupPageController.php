<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Download;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Manager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Modes;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Target;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The page of the plugin in Vito: every site with its backups, a backup or a restore at the press of a button.
 */
class SiteBackupPageController extends Controller
{
    public const string PATH = 'site-backups';

    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();

        $servers = $request->user()->allServers()->with(['project', 'sites'])->orderBy('name')
            // Inside the Backups page of one server only that server is shown.
            ->when($request->filled('server'), fn ($query) => $query->where('servers.id', $request->integer('server')))
            ->get();
        $sites = $servers->flatMap->sites->pluck('id');
        $plans = SitePlan::query()->whereIn('site_id', $sites)->get()->keyBy('site_id');
        $runs = SiteRun::query()->whereIn('site_id', $sites)->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('site_id');
        $restores = SiteRestore::query()->whereIn('site_id', $sites)->orderByDesc('id')->get()->groupBy('site_id');

        return view()->file(dirname(__DIR__, 2).'/resources/views/site-backups.blade.php', [
            'servers' => $servers,
            'plans' => $plans,
            'runs' => $runs,
            'restores' => $restores,
            'storages' => fn (Server $server) => StorageProvider::query()->where(fn ($query) => $query->whereNull('project_id')->orWhere('project_id', $server->project_id))->get()->filter(fn (StorageProvider $storage): bool => Target::supports($storage)),
            'canChange' => fn (Site $site): bool => (bool) $request->user()->can('update', [$site, $site->server]),
            'busy' => $runs->flatten()->contains(fn (SiteRun $run): bool => $run->isOpen()) || $restores->flatten()->contains(fn (SiteRestore $restore): bool => $restore->isOpen()),
            'standard' => SiteSettings::retention(),
            'isAdmin' => $request->user()->isAdmin(),
            'startsAt' => Manager::STARTS_AT.' '.config('app.timezone'),
            'embed' => $request->boolean('embed'),
            'query' => array_filter(['embed' => $request->boolean('embed') ? 1 : null, 'server' => $request->filled('server') ? $request->integer('server') : null]),
        ]);
    }

    /**
     * The address of a static file of the plugin, with a stamp of the file so browsers fetch a new version after an update.
     */
    public static function asset(string $file): string
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.$file;

        return url('/'.self::PATH.'/assets/'.substr(md5((string) @filemtime($path).$file), 0, 10).'/'.$file);
    }

    public function file(string $stamp, string $file): BinaryFileResponse
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.basename($file);

        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    /**
     * Back up every site of a server that is not backed up yet, to the chosen storage.
     */
    public function enableServer(Request $request, Manager $manager, int $server): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $server = $request->user()->allServers()->with('sites')->findOrFail($server);
        $added = 0;

        foreach ($server->sites as $site) {
            if ($request->user()->can('update', [$site, $server]) && ! SitePlan::query()->where('site_id', $site->id)->exists()) {
                $manager->plan($site, ['storage' => $request->integer('storage')]);
                $added++;
            }
        }

        return $this->back("{$added} sites of {$server->name} are backed up from now on. Their first backup starts within a minute, one site after the other.");
    }

    /**
     * Set how long the backups of all sites are kept that have no numbers of their own.
     */
    public function standard(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();
        abort_unless($request->user()->isAdmin(), 403);

        SiteSettings::keep(array_filter($request->validate(Retention::rules()), fn (mixed $value): bool => $value !== null));

        return $this->back('Sites keep '.Retention::describe(...SiteSettings::retention()).'. What is older is deleted after the next backup of each site.');
    }

    public function plan(Request $request, Manager $manager, int $site): RedirectResponse
    {
        $site = $this->changeable($request, $site);
        $what = [];

        // The form of what is backed up sends the mode and the lists as text, one entry a line.
        if ($request->has('mode')) {
            $lines = fn (string $field): array => array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) $request->input($field)) ?: []), fn (string $line): bool => $line !== ''));
            $what = ['mode' => (string) $request->input('mode'), 'paths' => $lines('paths'), 'databases' => $lines('databases') ?: null];
        }

        try {
            $plan = $manager->plan($site, array_filter([
                ...$what,
                'storage' => $request->filled('storage') ? $request->integer('storage') : null,
                'enabled' => $request->has('enabled') ? $request->boolean('enabled') : null,
                'own_retention' => $request->has('own_retention') ? $request->boolean('own_retention') : null,
                ...$request->only(array_keys(Retention::STANDARD)),
            ], fn (mixed $value, string $key): bool => $value !== null || in_array($key, ['paths', 'databases'], true), ARRAY_FILTER_USE_BOTH), (bool) $request->user()->isAdmin());
        } catch (ValidationException $exception) {
            return $this->back((string) collect($exception->errors())->flatten()->first());
        }

        if ($what !== []) {
            return $this->back("{$site->domain}: ".Modes::describe($plan->modeOrAuto(), Modes::deployed($site)).' from the next backup on.');
        }

        if ($request->hasAny(['own_retention', ...array_keys(Retention::STANDARD)])) {
            return $this->back("{$site->domain} keeps {$plan->describe()}. What is older is deleted after its next backup.");
        }

        return $this->back($request->has('enabled') && ! $request->boolean('enabled')
            ? "{$site->domain} is no longer backed up. The backups it has stay."
            : "{$site->domain} is backed up every night.");
    }

    public function run(Request $request, Manager $manager, int $site): RedirectResponse
    {
        $site = $this->changeable($request, $site);
        abort_unless(SitePlan::query()->where('site_id', $site->id)->exists(), 422);

        $manager->queue($site);
        $manager->startWaiting();

        return $this->back("A backup of {$site->domain} was started. This page refreshes until it is done.");
    }

    public function restore(Request $request, Manager $manager, int $run): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $run = SiteRun::query()->with(['site.server'])->findOrFail($run);
        abort_if($run->site === null, 404);
        $this->changeable($request, $run->site_id);

        if (trim((string) $request->input('confirm')) !== $run->domain) {
            return $this->back("Nothing was restored: type the domain {$run->domain} to confirm, because a restore replaces what is there now.");
        }

        try {
            $manager->restore($run, (string) $request->input('what', 'all'));
            $manager->startWaiting();
        } catch (ValidationException $exception) {
            return $this->back(collect($exception->errors())->flatten()->first());
        }

        return $this->back("{$run->domain} is being restored from the backup of {$run->created_at?->toDayDateTimeString()}. The present state is backed up first.");
    }

    /**
     * Download the archive of a backup: the browser is sent to a signed link of the storage.
     */
    public function download(Request $request, int $run): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $run = SiteRun::query()->whereIn('server_id', $request->user()->allServers()->select('servers.id'))->with(['storage', 'server'])->findOrFail($run);
        // An archive holds the database of the site with everything in it: for those who may change the site.
        abort_unless($run->server !== null && $request->user()->can('update', $run->server), 403);

        $url = Download::url($run);

        return $url !== null ? redirect()->away($url) : $this->back('This backup cannot be downloaded from here: its storage is a directory on the server and hands out no links.');
    }

    private function changeable(Request $request, int $site): Site
    {
        app(SchemaManager::class)->ensureInstalled();

        $site = Site::query()->whereIn('server_id', $request->user()->allServers()->select('servers.id'))->with('server')->findOrFail($site);
        abort_unless($request->user()->can('update', [$site, $site->server]), 403);

        return $site;
    }

    private function back(string $message): RedirectResponse
    {
        // Inside Vito's layout the page runs in a frame and shows one server; both have to survive a form.
        $query = array_filter(['embed' => request()->boolean('embed') ? 1 : null, 'server' => request()->filled('server') ? request()->integer('server') : null]);

        return redirect()->to(url('/'.self::PATH).($query === [] ? '' : '?'.http_build_query($query)))->with('site-backups.status', $message);
    }
}
