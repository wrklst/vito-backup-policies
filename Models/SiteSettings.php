<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models;

use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;
use Illuminate\Database\Eloquent\Model;

/**
 * How long the backups of all sites are kept that have no numbers of their own. One row, for the whole Vito.
 *
 * @property int $id
 * @property int $daily
 * @property int $weekly
 * @property int $monthly
 * @property int $yearly
 */
class SiteSettings extends Model
{
    protected $table = SchemaManager::SETTINGS;

    protected $guarded = [];

    /**
     * @return array{daily: int, weekly: int, monthly: int, yearly: ?int}
     */
    public static function retention(): array
    {
        $row = self::query()->first();

        return $row === null ? Retention::STANDARD : ['daily' => $row->daily, 'weekly' => $row->weekly, 'monthly' => $row->monthly, 'yearly' => $row->yearly];
    }

    /**
     * @param  array<string, mixed>  $numbers
     */
    public static function keep(array $numbers): void
    {
        $row = self::query()->first() ?? new self;
        $row->fill([...self::retention(), ...$numbers])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['daily' => 'integer', 'weekly' => 'integer', 'monthly' => 'integer', 'yearly' => 'integer'];
    }
}
