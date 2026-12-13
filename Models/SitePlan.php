<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models;

use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * That a site is backed up by the plugin, where to, and how long its backups are kept.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property int $storage_id
 * @property bool $enabled
 * @property ?list<string> $databases
 * @property ?list<string> $excludes
 * @property int $daily
 * @property int $weekly
 * @property int $monthly
 * @property ?int $yearly
 * @property ?Site $site
 * @property ?Server $server
 * @property ?StorageProvider $storage
 */
class SitePlan extends Model
{
    protected $table = SchemaManager::PLANS;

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

    /**
     * @return HasMany<SiteRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(SiteRun::class, 'site_id', 'site_id');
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
            'enabled' => 'boolean',
            'databases' => 'array',
            'excludes' => 'array',
            'daily' => 'integer',
            'weekly' => 'integer',
            'monthly' => 'integer',
            'yearly' => 'integer',
        ];
    }
}
