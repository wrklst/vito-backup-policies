<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Console;

use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Manager;
use Illuminate\Console\Command;

class TickCommand extends Command
{
    protected $signature = 'site-backups:tick';

    protected $description = 'Look after the backups of sites: see how running ones are doing, put due ones in line, start what can start';

    public function handle(Manager $manager): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $manager->tick();

        return self::SUCCESS;
    }
}
