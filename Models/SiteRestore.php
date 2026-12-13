<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models;

use App\Models\Server;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A backup being put back onto its site: the files, the databases, or both.
 *
 * @property int $id
 * @property int $run_id
 * @property int $site_id
 * @property int $server_id
 * @property ?int $safety_run_id
 * @property string $what
 * @property string $status
 * @property ?string $message
 * @property ?string $log
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?SiteRun $run
 * @property ?SiteRun $safetyRun
 * @property ?Site $site
 * @property ?Server $server
 */
class SiteRestore extends Model
{
    /** Waiting for the backup of the present state to finish. */
    public const string WAITING = 'waiting';

    public const string RUNNING = 'running';

    public const string RESTORED = 'restored';

    public const string FAILED = 'failed';

    public const array WHAT = ['all', 'files', 'database'];

    protected $table = SchemaManager::RESTORES;

    protected $guarded = [];

    /**
     * @return BelongsTo<SiteRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(SiteRun::class, 'run_id');
    }

    /**
     * @return BelongsTo<SiteRun, $this>
     */
    public function safetyRun(): BelongsTo
    {
        return $this->belongsTo(SiteRun::class, 'safety_run_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::WAITING, self::RUNNING], true);
    }

    public function workDirectory(): string
    {
        return "/home/vito/.site-backups/restore-{$this->id}";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
