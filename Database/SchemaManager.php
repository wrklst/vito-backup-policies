<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SchemaManager
{
    public const string TABLE = 'backup_policies';

    public const string PLANS = 'site_backup_plans';

    public const string RUNS = 'site_backup_runs';

    public const string RESTORES = 'site_backup_restores';

    public const string SETTINGS = 'site_backup_settings';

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

        if (! Schema::hasTable(self::PLANS)) {
            Schema::create(self::PLANS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id')->unique();
                $table->unsignedBigInteger('server_id')->index();
                $table->unsignedBigInteger('storage_id');
                $table->boolean('enabled')->default(true);
                // Names of the databases that belong to the site. Null lets the plugin look for them.
                $table->json('databases')->nullable();
                $table->json('excludes')->nullable();
                $table->unsignedInteger('daily')->default(7);
                $table->unsignedInteger('weekly')->default(4);
                $table->unsignedInteger('monthly')->default(12);
                $table->unsignedInteger('yearly')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable(self::SETTINGS)) {
            Schema::create(self::SETTINGS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('daily');
                $table->unsignedInteger('weekly');
                $table->unsignedInteger('monthly');
                $table->unsignedInteger('yearly');
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn(self::PLANS, 'own_retention')) {
            Schema::table(self::PLANS, function (Blueprint $table): void {
                // Without its own numbers a site follows the standard of all sites.
                $table->boolean('own_retention')->default(false);
            });
            // Up to 0.3 every plan carried numbers. Those somebody chose stay with the site.
            DB::table(self::PLANS)->whereNot(fn ($query) => $query->where(['daily' => 7, 'weekly' => 4, 'monthly' => 12])->whereNull('yearly'))->update(['own_retention' => true]);
        }

        if (! Schema::hasColumn(self::PLANS, 'mode')) {
            Schema::table(self::PLANS, function (Blueprint $table): void {
                // What a backup holds, by the kind of site. Null: found out at every backup.
                $table->string('mode')->nullable();
                // Files and folders listed by hand, in any mode.
                $table->json('paths')->nullable();
            });
        }

        if (! Schema::hasTable(self::RUNS)) {
            Schema::create(self::RUNS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id')->index();
                $table->unsignedBigInteger('server_id')->index();
                $table->unsignedBigInteger('storage_id');
                $table->string('domain');
                $table->string('status')->index();
                $table->string('trigger')->default('schedule');
                // Where the archive lies in the storage.
                $table->string('path', 1000)->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->unsignedBigInteger('files')->nullable();
                $table->json('databases')->nullable();
                $table->text('message')->nullable();
                $table->text('log')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn(self::RUNS, 'mode')) {
            Schema::table(self::RUNS, fn (Blueprint $table) => $table->string('mode')->nullable());
        }

        if (! Schema::hasTable(self::RESTORES)) {
            Schema::create(self::RESTORES, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('run_id')->index();
                $table->unsignedBigInteger('site_id')->index();
                $table->unsignedBigInteger('server_id')->index();
                // The backup of the state before the restore, taken first.
                $table->unsignedBigInteger('safety_run_id')->nullable();
                $table->string('what')->default('all');
                $table->string('status')->index();
                $table->text('message')->nullable();
                $table->text('log')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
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
        // The archives in the storage stay; only what the plugin knew about them goes.
        Schema::dropIfExists(self::PLANS);
        Schema::dropIfExists(self::SETTINGS);
        Schema::dropIfExists(self::RUNS);
        Schema::dropIfExists(self::RESTORES);
        self::$ready = false;
    }
}
