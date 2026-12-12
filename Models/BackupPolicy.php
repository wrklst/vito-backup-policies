<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models;

use App\Models\Backup;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How long the files of one Vito backup are kept.
 *
 * @property int $id
 * @property int $backup_id
 * @property ?int $site_id
 * @property int $daily
 * @property int $weekly
 * @property int $monthly
 * @property ?int $yearly
 * @property ?Carbon $pruned_at
 * @property ?Backup $backup
 */
class BackupPolicy extends Model
{
    /**
     * What Vito is told to keep. Vito deletes the oldest files beyond this number on its own, so it has to be more
     * than a policy can ever keep.
     */
    public const int VITO_KEEPS = 100000;

    protected $table = SchemaManager::TABLE;

    protected $guarded = [];

    /**
     * @return BelongsTo<Backup, $this>
     */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    public function describe(): string
    {
        return "{$this->daily} daily, {$this->weekly} weekly, {$this->monthly} monthly, ".($this->yearly === null ? 'one of every year' : "{$this->yearly} yearly");
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'daily' => 'integer',
            'weekly' => 'integer',
            'monthly' => 'integer',
            'yearly' => 'integer',
            'pruned_at' => 'datetime',
        ];
    }
}
