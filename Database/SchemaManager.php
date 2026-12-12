<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SchemaManager
{
    public const string TABLE = 'backup_policies';

    private static bool $ready = false;

    public function ensureInstalled(): void
    {
        if (self::$ready) {
            return;
        }

        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('backup_id')->unique();
                $table->unsignedBigInteger('site_id')->nullable()->index();
                $table->unsignedInteger('daily')->default(7);
                $table->unsignedInteger('weekly')->default(4);
                $table->unsignedInteger('monthly')->default(12);
                // No number means one backup of every year is kept.
                $table->unsignedInteger('yearly')->nullable();
                $table->timestamp('pruned_at')->nullable();
                $table->timestamps();
            });
        }

        self::$ready = true;
    }

    public static function forget(): void
    {
        self::$ready = false;
    }

    public function uninstall(): void
    {
        // The policies go; the backups and their files are Vito's and stay as they are.
        Schema::dropIfExists(self::TABLE);
        self::$ready = false;
    }
}
