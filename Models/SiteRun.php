<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models;

use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One backup of a site: one archive in the storage that holds its files and its databases.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property int $storage_id
 * @property string $domain
 * @property string $status
 * @property string $trigger
 * @property ?string $path
 * @property ?int $size
 * @property ?int $files
 * @property ?string $mode What the backup holds, as the server found it out.
 * @property ?list<array{name: string, tables: int, bytes: int}> $databases
 * @property ?string $message
 * @property ?string $log
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $created_at
 * @property ?Site $site
 * @property ?Server $server
 * @property ?StorageProvider $storage
 */
class SiteRun extends Model
{
    /** Waiting for its turn: one backup runs on a server at a time. */
    public const string PENDING = 'pending';

    public const string RUNNING = 'running';

    public const string CREATED = 'created';

    public const string FAILED = 'failed';

    public const string SCHEDULE = 'schedule';

    public const string MANUAL = 'manual';

    public const string BEFORE_RESTORE = 'before_restore';

    protected $table = SchemaManager::RUNS;

    protected $guarded = [];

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

    /**
     * @return BelongsTo<StorageProvider, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(StorageProvider::class, 'storage_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::PENDING, self::RUNNING], true);
    }

    /**
     * The directory on the server the run works in.
     */
    public function workDirectory(): string
    {
        return "/home/vito/.site-backups/run-{$this->id}";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'files' => 'integer',
            'databases' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
