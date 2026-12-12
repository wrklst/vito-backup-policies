<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Actions;

use App\Actions\Backup\ManageBackupFile;
use App\Enums\BackupFileStatus;
use App\Models\BackupFile;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\BackupPolicy;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;

/**
 * Deletes the backup files a policy no longer keeps, through Vito, which removes them from the storage as well.
 */
class Prune
{
    /**
     * @return array{kept: int, deleted: list<int>}
     */
    public function run(BackupPolicy $policy, bool $dryRun = false): array
    {
        $backup = $policy->backup;

        if ($backup === null) {
            // The backup was deleted in Vito; its policy has nothing left to decide.
            if (! $dryRun) {
                $policy->delete();
            }

            return ['kept' => 0, 'deleted' => []];
        }

        // Should the number have been lowered in Vito, Vito would delete what the policy wants to keep.
        if (! $dryRun && $backup->keep_backups < BackupPolicy::VITO_KEEPS) {
            $backup->keep_backups = BackupPolicy::VITO_KEEPS;
            $backup->save();
        }

        // Only finished archives count and only they are ever deleted. A backup that is being taken, restored
        // or deleted, or that failed, is left to Vito.
        $files = $backup->files()->whereIn('status', [BackupFileStatus::CREATED, BackupFileStatus::RESTORED, BackupFileStatus::RESTORE_FAILED])->get()->keyBy('id');

        $keep = Retention::keep(
            $files->map(fn (BackupFile $file) => $file->created_at)->all(),
            $policy->daily, $policy->weekly, $policy->monthly, $policy->yearly,
        );

        $expired = $files->except($keep);

        if (! $dryRun) {
            $expired->each(fn (BackupFile $file) => app(ManageBackupFile::class)->delete($file));
            $policy->forceFill(['pruned_at' => now()])->save();
        }

        return ['kept' => count($keep), 'deleted' => array_values($expired->modelKeys())];
    }
}
