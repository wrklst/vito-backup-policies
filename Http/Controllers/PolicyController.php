<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers;

use App\Actions\Backup\ManageBackup;
use App\Actions\Backup\RunBackup;
use App\Enums\BackupFileStatus;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Actions\ApplyPolicy;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Actions\Prune;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\BackupPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Vito's API has nothing for backups. These endpoints add what a tool needs to set them up: list the backups of a
 * server, give a site its backups with a retention policy, put an existing backup under a policy.
 */
class PolicyController extends Controller
{
    public function index(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('viewAny', [Backup::class, $server]);

        $policies = BackupPolicy::query()->whereIn('backup_id', Backup::query()->where('server_id', $server->id)->select('id'))->get()->keyBy('backup_id');

        return response()->json(['data' => Backup::query()->where('server_id', $server->id)->with(['database'])->get()->map(fn (Backup $backup): array => [
            'id' => $backup->id,
            'type' => $backup->type->value,
            'path' => $backup->path,
            'database' => $backup->database?->name,
            'storage' => $backup->storage_id,
            'interval' => $backup->interval,
            'status' => $backup->status?->value,
            'site' => $policies->get($backup->id)?->site_id,
            'policy' => ($policy = $policies->get($backup->id)) ? ['daily' => $policy->daily, 'weekly' => $policy->weekly, 'monthly' => $policy->monthly, 'yearly' => $policy->yearly] : null,
            'files' => $backup->files()->where('status', BackupFileStatus::CREATED)->count(),
            'last_file' => ($last = $backup->files()->orderByDesc('id')->first()) ? ['id' => $last->id, 'status' => $last->status->value, 'message' => $last->message, 'log' => $last->status === BackupFileStatus::FAILED ? $this->failureLog($last) : null, 'size' => $last->size, 'created_at' => $last->created_at->toIso8601String()] : null,
        ])->values()]);
    }

    /**
     * What the server answered when a run failed. Vito only records "SSH command failed with an error" with the
     * backup; the reason (a file tar could not read, a refused upload) is in the log of the command.
     */
    private function failureLog(BackupFile $file): ?string
    {
        try {
            $logs = ServerLog::query()
                ->where('server_id', $file->backup->server_id)
                ->where('is_remote', false)
                ->whereBetween('created_at', [$file->created_at->copy()->subSeconds(5), $file->updated_at->copy()->addSeconds(5)])
                ->orderByDesc('id')->limit(40)->get();

            foreach ($logs as $log) {
                $content = (string) $log->getContent(40);

                // Backups of one server run side by side; the log of this run names its archive.
                if (str_contains($content, $file->name)) {
                    return Str::limit((string) preg_replace('/(AWS_[A-Z_]+=|password=|secret=)\S+/i', '$1…', $content), 3000);
                }
            }
        } catch (Throwable) {
            // The log is an aid. Without it the list still answers.
        }

        return null;
    }

    public function site(Request $request, Project $project, Server $server, Site $site): JsonResponse
    {
        $this->prepare($project, $server);
        abort_unless($site->server_id === $server->id, 404, 'Site not found in server');
        $this->authorize('create', [Backup::class, $server]);

        return response()->json(app(ApplyPolicy::class)->toSite($server, $site, $request->all(), $request->user()));
    }

    public function backup(Request $request, Project $project, Server $server, Backup $backup): JsonResponse
    {
        $this->prepare($project, $server);
        abort_unless($backup->server_id === $server->id, 404, 'Backup not found in server');
        $this->authorize('update', $backup);

        $policy = app(ApplyPolicy::class)->toBackup($backup, $request->all());

        return response()->json(['id' => $backup->id, 'keeps' => $policy->describe()]);
    }

    /**
     * Take a backup now, as "Run" on Vito's Backups page does. For a backup whose last run failed, or before a
     * change to the site.
     */
    public function run(Project $project, Server $server, Backup $backup): JsonResponse
    {
        $this->prepare($project, $server);
        abort_unless($backup->server_id === $server->id, 404, 'Backup not found in server');
        $this->authorize('update', $backup);

        if ($backup->files()->where('status', BackupFileStatus::CREATING)->exists()) {
            return response()->json(['id' => $backup->id, 'started' => false, 'message' => 'A backup is being taken already.'], 409);
        }

        $file = app(RunBackup::class)->run($backup);

        return response()->json(['id' => $backup->id, 'started' => true, 'file' => $file->id]);
    }

    /**
     * Delete one of Vito's own backups with its files in the storage, as "Delete" on Vito's Backups page does. For
     * the move to the backups the plugin takes itself.
     */
    public function destroy(Project $project, Server $server, Backup $backup): JsonResponse
    {
        $this->prepare($project, $server);
        abort_unless($backup->server_id === $server->id, 404, 'Backup not found in server');
        $this->authorize('delete', $backup);

        if ($backup->files()->where('status', BackupFileStatus::CREATING)->exists()) {
            return response()->json(['id' => $backup->id, 'deleted' => false, 'message' => 'A backup is being taken. Delete it when that is done.'], 409);
        }

        $files = $backup->files()->count();
        BackupPolicy::query()->where('backup_id', $backup->id)->delete();
        app(ManageBackup::class)->delete($backup);

        return response()->json(['id' => $backup->id, 'deleted' => true, 'files' => $files]);
    }

    public function prune(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('create', [Backup::class, $server]);

        $dryRun = $request->boolean('dry_run');

        return response()->json(['dry_run' => $dryRun, 'data' => BackupPolicy::query()
            ->whereIn('backup_id', Backup::query()->where('server_id', $server->id)->select('id'))->with('backup')->get()
            ->map(fn (BackupPolicy $policy): array => ['backup' => $policy->backup_id, ...app(Prune::class)->run($policy, $dryRun)])->values()]);
    }

    private function prepare(Project $project, Server $server): void
    {
        abort_unless($project->id === $server->project_id, 404, 'Server not found in project');

        app(SchemaManager::class)->ensureInstalled();
    }
}
