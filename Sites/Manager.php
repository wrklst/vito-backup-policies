<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites;

use App\Facades\Notifier;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Notifications\SiteBackupFailed;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Backups of whole sites, taken by the plugin itself: files and databases in one archive, one site of a server after
 * the other, every night.
 */
class Manager
{
    public const string VERSION = '0.5.0';

    /**
     * When the nightly round starts, in the timezone Vito runs in.
     */
    public const string STARTS_AT = '01:00';

    /**
     * How often a backup is tried in one night before it is left for the next.
     */
    public const int ATTEMPTS = 3;

    /**
     * After this many hours without a result a run counts as lost.
     */
    public const int GIVE_UP_AFTER_HOURS = 12;

    /**
     * Have a site backed up, or change how.
     *
     * @param  array<string, mixed>  $input
     * @param  bool  $anywhere  Whether files and folders outside the site may be listed: only by an administrator of
     *                          Vito, because the backup reads them as root and whoever may change the site may
     *                          download its archive.
     */
    public function plan(Site $site, array $input, bool $anywhere = false): SitePlan
    {
        $existing = SitePlan::query()->where('site_id', $site->id)->first();

        $input = Validator::make($input, [
            'storage' => [$existing ? 'nullable' : 'required', 'integer'],
            'enabled' => ['nullable', 'boolean'],
            'databases' => ['nullable', 'array'],
            'databases.*' => ['string', 'regex:/^[A-Za-z0-9_$-]+$/'],
            'excludes' => ['nullable', 'array'],
            'excludes.*' => ['string', 'max:255'],
            'own_retention' => ['nullable', 'boolean'],
            'mode' => ['nullable', 'string', 'in:'.implode(',', Modes::ALL)],
            'paths' => ['nullable', 'array', 'max:50'],
            'paths.*' => ['string', 'max:500'],
            ...Retention::rules(),
        ])->validate();

        foreach ($input['paths'] ?? [] as $listed) {
            if (! Modes::validPath($listed)) {
                throw ValidationException::withMessages(['paths' => "Not a path that can be backed up: {$listed}. Plain characters only, no way up with \"..\"."]);
            }

            if (str_starts_with($listed, '/') && ! $anywhere && ! in_array($listed, $existing->paths ?? [], true)) {
                throw ValidationException::withMessages(['paths' => "Only an administrator of Vito may list files outside the site: {$listed}. Write it relative to the site."]);
            }
        }

        $mode = array_key_exists('mode', $input) ? ($input['mode'] === Modes::AUTO ? null : $input['mode']) : $existing?->mode;
        $paths = array_key_exists('paths', $input) ? array_values(array_unique(array_map(fn (string $listed): string => rtrim($listed, '/') ?: '/', $input['paths'] ?? []))) : ($existing->paths ?? []);
        $databases = array_key_exists('databases', $input) ? $input['databases'] : $existing?->databases;

        if ($mode === Modes::CUSTOM && $paths === [] && ($databases ?? []) === []) {
            throw ValidationException::withMessages(['paths' => 'List at least one file, folder or database to back up.']);
        }

        $storage = isset($input['storage'])
            ? StorageProvider::query()->where('id', $input['storage'])->where(fn ($query) => $query->whereNull('project_id')->orWhere('project_id', $site->server->project_id))->first()
            : $existing?->storage;

        if ($storage === null) {
            throw ValidationException::withMessages(['storage' => 'The storage provider was not found in the project of the site.']);
        }

        if (! Target::supports($storage)) {
            throw ValidationException::withMessages(['storage' => "Storage providers of the type \"{$storage->provider}\" are not supported for site backups yet. Use an S3 storage or a local directory."]);
        }

        // Numbers that are sent become the site's own. `own_retention` = false takes it back to the standard of all sites.
        $sent = array_filter(array_intersect_key($input, Retention::STANDARD), fn (mixed $value, string $key): bool => $value !== null || $key === 'yearly', ARRAY_FILTER_USE_BOTH);
        $own = (bool) ($input['own_retention'] ?? ($sent !== [] || $existing?->own_retention));
        $numbers = [...($existing?->retention() ?? SiteSettings::retention()), ...$sent];

        return SitePlan::query()->updateOrCreate(['site_id' => $site->id], [
            'server_id' => $site->server_id,
            'storage_id' => $storage->id,
            'enabled' => $input['enabled'] ?? $existing->enabled ?? true,
            'databases' => $databases,
            'mode' => $mode,
            'paths' => $paths === [] ? null : $paths,
            'excludes' => array_key_exists('excludes', $input) ? $input['excludes'] : $existing?->excludes,
            'own_retention' => $own,
            ...$numbers,
        ]);
    }

    /**
     * Put a backup of the site in line. It starts when no other backup or restore runs on its server.
     */
    public function queue(Site $site, string $trigger = SiteRun::MANUAL): SiteRun
    {
        $plan = SitePlan::query()->where('site_id', $site->id)->firstOrFail();

        $open = SiteRun::query()->where('site_id', $site->id)->whereIn('status', [SiteRun::PENDING, SiteRun::RUNNING])->first();

        if ($open !== null && $trigger !== SiteRun::BEFORE_RESTORE) {
            return $open;
        }

        $moment = now();

        return SiteRun::query()->create([
            'site_id' => $site->id,
            'server_id' => $site->server_id,
            'storage_id' => $plan->storage_id,
            'domain' => $site->domain,
            'status' => SiteRun::PENDING,
            'trigger' => $trigger,
            'path' => Target::for($plan->storage)->key(sprintf(
                'site-backups/%s/%s/%s/%s-%s.tar.gz',
                Str::slug((string) $site->server->name), $site->domain, $moment->format('Y'), $site->domain, $moment->format('Ymd-His'),
            )),
        ]);
    }

    /**
     * Put a backup back onto its site. Unless told otherwise the present state is backed up first.
     */
    public function restore(SiteRun $run, string $what = 'all', bool $safetyBackup = true): SiteRestore
    {
        if ($run->status !== SiteRun::CREATED || $run->site === null) {
            throw ValidationException::withMessages(['run' => 'Only a finished backup of a site that still exists can be restored.']);
        }

        if (! in_array($what, SiteRestore::WHAT, true)) {
            throw ValidationException::withMessages(['what' => 'Restore "all", "files" or "database".']);
        }

        if (SiteRestore::query()->where('site_id', $run->site_id)->whereIn('status', [SiteRestore::WAITING, SiteRestore::RUNNING])->exists()) {
            throw ValidationException::withMessages(['run' => 'The site is being restored already.']);
        }

        $safety = $safetyBackup && SitePlan::query()->where('site_id', $run->site_id)->exists()
            ? $this->queue($run->site, SiteRun::BEFORE_RESTORE)
            : null;

        return SiteRestore::query()->create([
            'run_id' => $run->id,
            'site_id' => $run->site_id,
            'server_id' => $run->server_id,
            'safety_run_id' => $safety?->id,
            'what' => $what,
            'status' => SiteRestore::WAITING,
        ]);
    }

    /**
     * One round of the clock: see how running work is doing, put due backups in line, start what can start.
     */
    public function tick(?CarbonInterface $now = null): void
    {
        $this->poll();
        $this->scheduleDue($now ?? now());
        $this->startWaiting();
    }

    /**
     * Put a backup in line for every site whose backup of this night is missing.
     */
    public function scheduleDue(CarbonInterface $now): int
    {
        $window = $now->copy()->setTimeFromTimeString(self::STARTS_AT);

        if ($window->gt($now)) {
            $window = $window->subDay();
        }

        $queued = 0;

        foreach (SitePlan::query()->where('enabled', true)->with(['site.server'])->get() as $plan) {
            if ($plan->site === null) {
                continue;
            }

            $runs = SiteRun::query()->where('site_id', $plan->site_id)->where('trigger', '!=', SiteRun::BEFORE_RESTORE)->where('created_at', '>=', $window)->get();
            $failed = $runs->where('status', SiteRun::FAILED);

            if ($runs->contains(fn (SiteRun $run): bool => $run->status !== SiteRun::FAILED)
                || $failed->count() >= self::ATTEMPTS
                // A failed backup is not tried again at once: what stood in its way may need a moment.
                || $failed->contains(fn (SiteRun $run): bool => $run->finished_at === null || $run->finished_at->gt($now->copy()->subMinutes(20)))) {
                continue;
            }

            $this->queue($plan->site, SiteRun::SCHEDULE);
            $queued++;
        }

        return $queued;
    }

    /**
     * Start the next backup or restore on every server that is free. One at a time per server: backups that pack
     * side by side slow the sites down and each other.
     */
    public function startWaiting(): void
    {
        $busy = fn (int $server): bool => SiteRun::query()->where('server_id', $server)->where('status', SiteRun::RUNNING)->exists()
            || SiteRestore::query()->where('server_id', $server)->where('status', SiteRestore::RUNNING)->exists();

        foreach (SiteRestore::query()->where('status', SiteRestore::WAITING)->with(['safetyRun', 'run', 'site.server'])->orderBy('id')->get() as $restore) {
            if ($restore->safetyRun !== null && $restore->safetyRun->status === SiteRun::FAILED) {
                $this->closeRestore($restore, SiteRestore::FAILED, 'The backup of the present state failed, so nothing was restored: '.$restore->safetyRun->message);

                continue;
            }

            if (($restore->safetyRun === null || $restore->safetyRun->status === SiteRun::CREATED) && ! $busy($restore->server_id)) {
                $this->launchRestore($restore);
            }
        }

        // A backup that a restore waits for goes first.
        $pending = SiteRun::query()->where('status', SiteRun::PENDING)->with(['site.server'])->orderByRaw('CASE WHEN `trigger` = ? THEN 0 ELSE 1 END', [SiteRun::BEFORE_RESTORE])->orderBy('id')->get();

        foreach ($pending->groupBy('server_id') as $server => $runs) {
            if (! $busy((int) $server)) {
                $this->launchRun($runs->first());
            }
        }
    }

    private function launchRun(SiteRun $run): void
    {
        $plan = SitePlan::query()->where('site_id', $run->site_id)->with('storage')->first();

        if ($run->site === null || $plan === null || $plan->storage === null) {
            $this->closeRun($run, SiteRun::FAILED, 'The site, or the storage its backups go to, no longer exists.');

            return;
        }

        try {
            $site = $run->site;
            $manifest = json_encode([
                'plugin' => 'wrklst/vito-backup-policies '.self::VERSION,
                'domain' => $site->domain,
                'aliases' => $site->aliases,
                'site_id' => $site->id,
                'type' => $site->type,
                'mode' => $plan->modeOrAuto(),
                'path' => $site->basePath(),
                'web_directory' => $site->web_directory,
                'user' => $site->user,
                'php_version' => $site->php_version,
                'server' => $site->server->name,
                'server_ip' => $site->server->ip,
                'taken_at' => now()->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            $script = Scripts::backup($run, $site, $plan, Target::for($plan->storage), $plan->databases ?? [], $plan->databases === null ? [$site->user] : [], (string) $manifest);

            $site->server->ssh()->exec(Scripts::launch($run->workDirectory(), $script), 'site-backup-start', $site->id);
            $run->forceFill(['status' => SiteRun::RUNNING, 'started_at' => now()])->save();
        } catch (Throwable $exception) {
            $this->closeRun($run, SiteRun::FAILED, 'The backup could not be started on the server: '.$exception->getMessage());
        }
    }

    private function launchRestore(SiteRestore $restore): void
    {
        $run = $restore->run;

        if ($restore->site === null || $run === null || $run->storage === null || $run->status !== SiteRun::CREATED) {
            $this->closeRestore($restore, SiteRestore::FAILED, 'The site, the backup or its storage no longer exists.');

            return;
        }

        try {
            $script = Scripts::restore($restore, $run, $restore->site, Target::for($run->storage));
            $restore->site->server->ssh()->exec(Scripts::launch($restore->workDirectory(), $script), 'site-restore-start', $restore->site_id);
            $restore->forceFill(['status' => SiteRestore::RUNNING, 'started_at' => now()])->save();
        } catch (Throwable $exception) {
            $this->closeRestore($restore, SiteRestore::FAILED, 'The restore could not be started on the server: '.$exception->getMessage());
        }
    }

    /**
     * Ask the servers how the running backups and restores are doing.
     */
    public function poll(): void
    {
        foreach (SiteRun::query()->where('status', SiteRun::RUNNING)->with(['server'])->get() as $run) {
            $state = $this->ask($run->server, $run->workDirectory(), $run->started_at);

            if ($state === null) {
                continue;
            }

            if ($state['status'] === null) {
                $run->forceFill(['log' => $state['log']])->save();

                continue;
            }

            $run->forceFill(['log' => $state['log'], 'size' => $state['size'], 'files' => $state['files'], 'mode' => $state['mode'], 'databases' => $state['databases']]);
            $this->closeRun($run, $state['status'] === SiteRun::CREATED ? SiteRun::CREATED : SiteRun::FAILED, $state['message']);
            $this->forget($run->server, $run->workDirectory());
        }

        foreach (SiteRestore::query()->where('status', SiteRestore::RUNNING)->with(['server'])->get() as $restore) {
            $state = $this->ask($restore->server, $restore->workDirectory(), $restore->started_at);

            if ($state === null) {
                continue;
            }

            if ($state['status'] === null) {
                $restore->forceFill(['log' => $state['log']])->save();

                continue;
            }

            $restore->forceFill(['log' => $state['log']]);
            $this->closeRestore($restore, $state['status'] === SiteRestore::RESTORED ? SiteRestore::RESTORED : SiteRestore::FAILED, $state['message']);
            $this->forget($restore->server, $restore->workDirectory());
        }
    }

    /**
     * @return array{status: ?string, message: ?string, size: ?int, files: ?int, mode: ?string, databases: list<array{name: string, tables: int, bytes: int}>, log: string}|null
     *                                                                                                                                                                           Null when the server could not be asked right now.
     */
    private function ask(?Server $server, string $directory, ?CarbonInterface $startedAt): ?array
    {
        $lost = fn (string $message): array => ['status' => 'failed', 'message' => $message, 'size' => null, 'files' => null, 'mode' => null, 'databases' => [], 'log' => ''];

        if ($server === null) {
            return $lost('The server no longer exists.');
        }

        try {
            $output = $server->ssh()->exec(Scripts::poll($directory), 'site-backup-poll');
        } catch (Throwable) {
            // The server may be rebooting. The work goes on there; it is asked again with the next round.
            return $startedAt !== null && $startedAt->lt(now()->subHours(self::GIVE_UP_AFTER_HOURS))
                ? $lost('The server could not be reached for '.self::GIVE_UP_AFTER_HOURS.' hours.')
                : null;
        }

        if (preg_match('/---STATUS---\n(.*)---ALIVE---\n(.*)---LOG---\n?(.*)$/s', $output, $parts) !== 1) {
            return null;
        }

        $state = [...Scripts::status($parts[1]), 'log' => Str::limit(trim($parts[3]), 12000, '')];

        if ($state['status'] === null && trim($parts[2]) !== 'yes') {
            return [...$state, 'status' => 'failed', 'message' => 'The script is no longer running on the server and left no result. Was the server restarted?'];
        }

        if ($state['status'] === null && $startedAt !== null && $startedAt->lt(now()->subHours(self::GIVE_UP_AFTER_HOURS))) {
            return [...$state, 'status' => 'failed', 'message' => 'Not done after '.self::GIVE_UP_AFTER_HOURS.' hours.'];
        }

        return $state;
    }

    private function closeRun(SiteRun $run, string $status, ?string $message): void
    {
        $run->forceFill(['status' => $status, 'message' => $status === SiteRun::CREATED ? null : Str::limit((string) $message, 1000), 'finished_at' => now()])->save();

        if ($status === SiteRun::CREATED) {
            rescue(fn () => $this->prune($run->site_id));

            return;
        }

        rescue(function () use ($run): void {
            if ($run->server !== null) {
                ServerLog::log($run->server, 'site-backup-failed', "Backup of {$run->domain}: {$run->message}\n\n{$run->log}", $run->site);
                Notifier::send($run->server, new SiteBackupFailed($run));
            }
        });
    }

    private function closeRestore(SiteRestore $restore, string $status, ?string $message): void
    {
        $restore->forceFill(['status' => $status, 'message' => $status === SiteRestore::RESTORED ? null : Str::limit((string) $message, 1000), 'finished_at' => now()])->save();
    }

    private function forget(?Server $server, string $directory): void
    {
        rescue(fn () => $server?->ssh()->exec(Scripts::forget($directory), 'site-backup-cleanup'), report: false);
    }

    /**
     * Delete the archives of a site that its policy no longer keeps.
     *
     * @return list<int> The backups that were deleted.
     */
    public function prune(int $siteId, bool $dryRun = false): array
    {
        $plan = SitePlan::query()->where('site_id', $siteId)->first();
        $runs = SiteRun::query()->where('site_id', $siteId)->where('status', SiteRun::CREATED)->with(['server', 'storage'])->get()->keyBy('id');

        if ($plan === null || $runs->isEmpty()) {
            return [];
        }

        // Backups taken before a restore stand beside the policy: they stay two weeks.
        $regular = $runs->where('trigger', '!=', SiteRun::BEFORE_RESTORE);
        $keep = Retention::keep($regular->map(fn (SiteRun $run) => $run->created_at)->all(), ...array_values($plan->retention()));

        $expired = $regular->except($keep)->merge($runs->where('trigger', SiteRun::BEFORE_RESTORE)->filter(fn (SiteRun $run): bool => $run->created_at->lt(now()->subDays(14))));

        // An archive a restore still needs is not deleted under it.
        $needed = SiteRestore::query()->whereIn('status', [SiteRestore::WAITING, SiteRestore::RUNNING])->pluck('run_id')->all();
        $expired = $expired->reject(fn (SiteRun $run): bool => in_array($run->id, $needed, true));

        if (! $dryRun) {
            $expired->each(fn (SiteRun $run) => $this->delete($run));
        }

        return array_values($expired->modelKeys());
    }

    /**
     * Delete a backup: its archive in the storage, then what the plugin knows about it.
     */
    public function delete(SiteRun $run): void
    {
        if ($run->status === SiteRun::CREATED && $run->path !== null) {
            if ($run->server === null || $run->storage === null) {
                // Without its server the archive cannot be reached from here. It stays in the storage.
                return;
            }

            $target = Target::for($run->storage);
            $run->server->ssh()->exec("set -e\nsay() { :; }\nfail() { echo \"\$*\"; exit 1; }\nmkdir -p /home/vito/.site-backups\n{$target->prepare()}\n{$target->remove($run->path)}", 'site-backup-delete');
        }

        $run->delete();
    }
}
