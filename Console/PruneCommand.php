<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Console;

use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Actions\Prune;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\BackupPolicy;
use Illuminate\Console\Command;
use Throwable;

class PruneCommand extends Command
{
    protected $signature = 'backup-policies:prune {--dry-run : Only tell what would be deleted}';

    protected $description = 'Delete the backup files that the policies of their backups no longer keep';

    public function handle(Prune $prune): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $deleted = 0;

        foreach (BackupPolicy::query()->with('backup')->get() as $policy) {
            try {
                $result = $prune->run($policy, (bool) $this->option('dry-run'));
                $deleted += count($result['deleted']);

                if ($result['deleted'] !== []) {
                    $this->line("Backup #{$policy->backup_id}: keeps {$result['kept']}, ".($this->option('dry-run') ? 'would delete ' : 'deletes ').count($result['deleted']).'.');
                }
            } catch (Throwable $exception) {
                // One backup that cannot be looked at must not keep the others from being tidied up.
                report($exception);
                $this->error("Backup #{$policy->backup_id}: {$exception->getMessage()}");
            }
        }

        $this->info(($this->option('dry-run') ? 'Would delete ' : 'Deleted ')."{$deleted} backup files.");

        return self::SUCCESS;
    }
}
