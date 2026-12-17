<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models;

use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Modes;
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
 * @property ?string $mode What the backup holds, see Modes. Null: found out at every backup.
 * @property ?list<string> $paths Files and folders listed by hand, in any mode.
 * @property bool $own_retention Whether the four numbers count, or the standard of all sites.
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

    public function modeOrAuto(): string
    {
        return in_array($this->mode, Modes::ALL, true) ? (string) $this->mode : Modes::AUTO;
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

    /**
     * @return array{daily: int, weekly: int, monthly: int, yearly: ?int}
     */
    public function retention(): array
    {
        return $this->own_retention
            ? ['daily' => $this->daily, 'weekly' => $this->weekly, 'monthly' => $this->monthly, 'yearly' => $this->yearly]
            : SiteSettings::retention();
    }

    public function describe(): string
    {
        return Retention::describe(...$this->retention());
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
            'paths' => 'array',
            'own_retention' => 'boolean',
            'daily' => 'integer',
            'weekly' => 'integer',
            'monthly' => 'integer',
            'yearly' => 'integer',
        ];
    }
}
