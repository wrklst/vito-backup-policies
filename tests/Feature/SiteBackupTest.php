<?php

use App\Facades\SSH;
use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteSettings;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Plugin;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Manager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Scripts;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Target;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    Queue::fake();
    Notification::fake();
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->site->update(['path' => '/home/shop/shop.example', 'user' => 'shop', 'domain' => 'shop.example']);
    $this->storage = StorageProvider::factory()->create(['user_id' => $this->user->id, 'provider' => 's3', 'profile' => 'offsite',
        'credentials' => ['key' => 'AKIAKEY', 'secret' => 's3cr3t', 'region' => 'eu-central-1', 'bucket' => 'backups', 'api_url' => 'https://s3.example.test', 'path' => 'vito']]);
    $this->base = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/site-backups";
    $this->manager = app(Manager::class);
});

/**
 * What the server answers when it is asked how a script is doing.
 */
function scriptState(string $status = '', bool $alive = true, string $log = '[01:00:02] Backup of shop.example'): string
{
    return "---STATUS---\n{$status}\n---ALIVE---\n".($alive ? 'yes' : 'no')."\n---LOG---\n{$log}\n";
}

function finishedRun(Site $site, StorageProvider $storage, int $daysAgo, string $trigger = SiteRun::SCHEDULE): SiteRun
{
    $run = SiteRun::query()->create(['site_id' => $site->id, 'server_id' => $site->server_id, 'storage_id' => $storage->id, 'domain' => $site->domain, 'status' => SiteRun::CREATED, 'trigger' => $trigger, 'path' => "vito/site-backups/x/{$daysAgo}.tar.gz", 'size' => 1000, 'files' => 10, 'finished_at' => now()->subDays($daysAgo)]);
    $run->forceFill(['created_at' => now()->subDays($daysAgo)->setTime(2, 0)])->save();

    return $run;
}

test('a site is put under backup over the api, with the storage of its project and the policy', function (): void {
    $this->putJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id, 'databases' => ['shop_db'], 'run' => true])
        ->assertOk()
        ->assertJsonPath('plan.enabled', true)
        ->assertJsonPath('plan.keeps', '7 daily, 4 weekly, 12 monthly')
        ->assertJsonPath('plan.own_retention', false)
        ->assertJsonPath('plan.yearly', 0)
        ->assertJsonPath('plan.databases', ['shop_db'])
        ->assertJsonPath('run.status', 'pending');

    $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.domain', 'shop.example')->assertJsonPath('data.0.plan.storage', $this->storage->id)->assertJsonPath('data.0.last.status', 'pending');

    // A storage the plugin cannot stream to is refused with the reason.
    $ftp = StorageProvider::factory()->create(['user_id' => $this->user->id, 'provider' => 'ftp', 'credentials' => []]);
    $this->putJson("{$this->base}/sites/{$this->site->id}", ['storage' => $ftp->id])->assertStatus(422)->assertJsonValidationErrors('storage');
});

test('a backup copies the files first, dumps the databases into the copy and sends one archive, started in the background', function (): void {
    $ssh = SSH::fake('started');
    $this->manager->plan($this->site, ['storage' => $this->storage->id, 'databases' => ['shop_db'], 'excludes' => ['wp-content/cache', '../etc', 'bad;rm']]);

    $run = $this->manager->queue($this->site);
    $this->manager->startWaiting();

    expect($run->refresh())->status->toBe(SiteRun::RUNNING)
        ->and($run->path)->toStartWith('vito/site-backups/'.Str::slug($this->server->name).'/shop.example/'.now()->format('Y').'/shop.example-')->toEndWith('.tar.gz');

    foreach ([
        'setsid nohup bash /home/vito/.site-backups/run-'.$run->id.'/run.sh',
        "SITE='/home/shop/shop.example'",
        'sudo cp -al "$SITE" "$R/snapshot/files"',
        "drop 'wp-content/cache'",
        // What is taken out of the copy is removed as root, so only where it really lies inside the copy.
        'case "$real" in "$R/snapshot/files"/*) sudo rm -rf --one-file-system "$real"; LINES+=("EXCLUDE=$1") ;;',
        // The script holds the credentials of the storage and does not stay on the disk while it runs.
        "exec >> \"\$R/log\" 2>&1\n# This file holds the credentials",
        "for DB in 'shop_db'; do",
        'mysqldump --single-transaction --quick --routines --triggers --no-tablespaces',
        'sudo tar -C "$R/snapshot" -cf - manifest.json contents database files',
        "aws s3 cp - 's3://backups/{$run->path}' --expected-size",
        "export AWS_ENDPOINT_URL='https://s3.example.test'",
        "aws s3api head-object --bucket 'backups' --key '{$run->path}'",
        '"domain": "shop.example"',
    ] as $part) {
        $ssh->assertExecutedContains($part);
    }

    // Paths that would leave the site, or carry a command, are not excluded from anything.
    $ssh->assertNotExecutedContains('../etc');
    $ssh->assertNotExecutedContains('bad;rm');
});

test('the scripts for the server are valid shell', function (string $kind): void {
    $this->manager->plan($this->site, ['storage' => $this->storage->id, 'databases' => ['shop_db'], 'excludes' => ['wp-content/cache']]);
    $run = finishedRun($this->site, $this->storage, 1);
    $plan = SitePlan::query()->firstOrFail();
    $restore = SiteRestore::query()->create(['run_id' => $run->id, 'site_id' => $this->site->id, 'server_id' => $this->server->id, 'what' => 'all', 'status' => SiteRestore::WAITING]);
    $local = StorageProvider::factory()->create(['user_id' => $this->user->id, 'provider' => 'local', 'credentials' => ['path' => '/backups']]);

    $script = match ($kind) {
        'backup to s3' => Scripts::backup($run, $this->site, $plan, Target::for($this->storage), ['shop_db'], [], '{"domain": "shop.example"}'),
        'backup to a directory' => Scripts::backup($run, $this->site, $plan, Target::for($local), [], ['shop'], '{}'),
        'restore from s3' => Scripts::restore($restore, $run, $this->site, Target::for($this->storage)),
        'restore from a directory' => Scripts::restore($restore, $run, $this->site, Target::for($local)),
        'start' => Scripts::launch('/home/vito/.site-backups/run-1', Scripts::backup($run, $this->site, $plan, Target::for($this->storage), ['shop_db'], [], '{}')),
        'ask' => Scripts::poll('/home/vito/.site-backups/run-1'),
    };

    $file = tempnam(sys_get_temp_dir(), 'site-backup');
    file_put_contents($file, $script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $output, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $output));
})->with(['backup to s3', 'backup to a directory', 'restore from s3', 'restore from a directory', 'start', 'ask']);

test('the aws cli is only installed from an archive amazon signed', function (): void {
    $prepare = Target::for($this->storage)->prepare();

    // Archive and signature over HTTPS, the key of the AWS CLI team from this code, the fingerprint of the signer.
    expect($prepare)->toContain('awscli-exe-linux-$(uname -m).zip" -o aws.zip')->toContain('.zip.sig" -o aws.zip.sig')
        ->toContain("'-----BEGIN PGP PUBLIC KEY BLOCK-----'")->toContain('VALIDSIG FB5DB77FD5C118B80511ADA8A6310ACC4672475C ')
        ->toContain('does not carry the signature of the AWS CLI team');

    // Unpacking and the installer of root come only after the check, inside its "then".
    expect(preg_match('/VALIDSIG [0-9A-F]{40} "; then\s+unzip -q aws\.zip && sudo \.\/aws\/install/', $prepare))->toBe(1)
        ->and(substr_count($prepare, 'unzip'))->toBe(1);
});

test('one backup runs on a server at a time, the next starts when it is done', function (): void {
    SSH::fake('started');
    $other = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'blog.example', 'path' => '/home/blog/blog.example', 'user' => 'blog']);
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $this->manager->plan($other, ['storage' => $this->storage->id]);

    $first = $this->manager->queue($this->site);
    $second = $this->manager->queue($other);
    $this->manager->startWaiting();

    expect($first->refresh()->status)->toBe(SiteRun::RUNNING)->and($second->refresh()->status)->toBe(SiteRun::PENDING);

    // Asking for the same site again gives the backup that is in line, not a second one.
    expect($this->manager->queue($other)->id)->toBe($second->id);

    SSH::fake(scriptState("STATUS=created\nSIZE=5000\nFILES=120\nDB=shop:12:300", alive: false, log: '[01:02:00] Done'));
    $this->manager->poll();

    expect($first->refresh())->status->toBe(SiteRun::CREATED)->size->toBe(5000)->files->toBe(120)->log->toContain('Done')
        ->and($first->databases)->toBe([['name' => 'shop', 'tables' => 12, 'bytes' => 300]]);

    SSH::fake('started');
    $this->manager->startWaiting();

    expect($second->refresh()->status)->toBe(SiteRun::RUNNING);
});

test('a failed backup tells why, with the log, and the project is notified', function (): void {
    SSH::fake('started');
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $run = $this->manager->queue($this->site);
    $this->manager->startWaiting();

    // Still running: only the log moves.
    SSH::fake(scriptState(log: '[01:00:05] Dumping the database shop'));
    $this->manager->poll();
    expect($run->refresh())->status->toBe(SiteRun::RUNNING)->log->toContain('Dumping the database shop');

    SSH::fake(scriptState("STATUS=failed\nMESSAGE=The database shop could not be dumped.", alive: false, log: 'mysqldump: Got error 1045'));
    $this->manager->poll();

    expect($run->refresh())->status->toBe(SiteRun::FAILED)->message->toBe('The database shop could not be dumped.')->log->toContain('Got error 1045');

    $this->getJson("{$this->base}/runs/{$run->id}")->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('log', 'mysqldump: Got error 1045');
});

test('a script that is gone without a result counts as failed, a server that does not answer is asked again', function (): void {
    SSH::fake('started');
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $run = $this->manager->queue($this->site);
    $this->manager->startWaiting();

    SSH::fake()->connectionWillFail();
    $this->manager->poll();
    expect($run->refresh()->status)->toBe(SiteRun::RUNNING);

    SSH::fake(scriptState(alive: false));
    $this->manager->poll();
    expect($run->refresh())->status->toBe(SiteRun::FAILED)->message->toContain('no longer running on the server');
});

test('every night each site gets one backup, a failed one is tried again later and three times at most', function (): void {
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $night = now()->setTime(1, 5);

    // Before the round starts nothing is due that was backed up in the last round.
    $yesterday = finishedRun($this->site, $this->storage, 0);
    $yesterday->forceFill(['created_at' => $night->copy()->subDay()->setTime(1, 10)])->save();
    expect($this->manager->scheduleDue($night->copy()->setTime(0, 30)))->toBe(0);

    expect($this->manager->scheduleDue($night))->toBe(1)
        ->and($this->manager->scheduleDue($night))->toBe(0);

    $run = SiteRun::query()->where('status', SiteRun::PENDING)->firstOrFail();
    expect($run->trigger)->toBe(SiteRun::SCHEDULE);

    // It failed just now: not again right away, but after a while, and not for ever.
    $run->forceFill(['status' => SiteRun::FAILED, 'finished_at' => $night->copy()->addMinutes(2), 'created_at' => $night])->save();
    expect($this->manager->scheduleDue($night->copy()->addMinutes(10)))->toBe(0)
        ->and($this->manager->scheduleDue($night->copy()->addMinutes(30)))->toBe(1);

    SiteRun::query()->where('status', SiteRun::PENDING)->update(['status' => SiteRun::FAILED, 'finished_at' => $night->copy()->addMinutes(31)]);
    expect($this->manager->scheduleDue($night->copy()->addMinutes(60)))->toBe(1);
    SiteRun::query()->where('status', SiteRun::PENDING)->update(['status' => SiteRun::FAILED, 'finished_at' => $night->copy()->addMinutes(61)]);
    expect($this->manager->scheduleDue($night->copy()->addMinutes(120)))->toBe(0);

    // A paused site is left alone.
    SiteRun::query()->delete();
    $this->manager->plan($this->site, ['enabled' => false]);
    expect($this->manager->scheduleDue($night))->toBe(0);
});

test('backups are kept by the policy, and the archive is deleted from the storage with the backup', function (): void {
    $ssh = SSH::fake('');
    $this->manager->plan($this->site, ['storage' => $this->storage->id, 'daily' => 2, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0]);
    $runs = collect([0, 1, 2, 3])->map(fn (int $days) => finishedRun($this->site, $this->storage, $days));
    $safety = finishedRun($this->site, $this->storage, 3, SiteRun::BEFORE_RESTORE);
    $old = finishedRun($this->site, $this->storage, 20, SiteRun::BEFORE_RESTORE);

    expect($this->manager->prune($this->site->id, dryRun: true))->toEqualCanonicalizing([$runs[2]->id, $runs[3]->id, $old->id])
        ->and(SiteRun::query()->count())->toBe(6);

    $this->manager->prune($this->site->id);

    expect(SiteRun::query()->pluck('id')->all())->toEqualCanonicalizing([$runs[0]->id, $runs[1]->id, $safety->id]);
    $ssh->assertExecutedContains("aws s3 rm 's3://backups/vito/site-backups/x/3.tar.gz'");
});

test('every site follows the standard until it has numbers of its own, over the api', function (): void {
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $plan = fn () => $this->getJson($this->base)->json('data.0.plan');

    $this->getJson("{$this->base}/retention")->assertOk()->assertExactJson(['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => 0, 'keeps' => '7 daily, 4 weekly, 12 monthly']);

    // The standard is the one of the whole Vito: for its admins.
    $this->user->update(['is_admin' => false]);
    $this->putJson("{$this->base}/retention", ['yearly' => 3])->assertForbidden();
    $this->user->update(['is_admin' => true]);
    $this->putJson("{$this->base}/retention", ['monthly' => 6, 'yearly' => 3])->assertOk()->assertJsonPath('keeps', '7 daily, 4 weekly, 6 monthly, 3 yearly');
    $this->putJson("{$this->base}/retention", ['daily' => 0])->assertStatus(422);

    expect($plan())->toMatchArray(['own_retention' => false, 'monthly' => 6, 'yearly' => 3]);

    // One number sent makes them the site's own; the others are what held before.
    $this->putJson("{$this->base}/sites/{$this->site->id}", ['yearly' => 0])->assertOk()->assertJsonPath('plan.keeps', '7 daily, 4 weekly, 6 monthly');
    $this->putJson("{$this->base}/retention", ['monthly' => 24])->assertOk();
    expect($plan())->toMatchArray(['own_retention' => true, 'monthly' => 6, 'yearly' => 0]);

    // Changing something else keeps that, and it can be given up again.
    $this->putJson("{$this->base}/sites/{$this->site->id}", ['enabled' => false])->assertOk()->assertJsonPath('plan.own_retention', true);
    $this->putJson("{$this->base}/sites/{$this->site->id}", ['own_retention' => false])->assertOk()->assertJsonPath('plan.keeps', '7 daily, 4 weekly, 24 monthly, 3 yearly');
});

test('a year back is kept and no yearly backups beyond it, unless asked for', function (): void {
    SSH::fake('');
    $this->travelTo('2026-12-12 12:00:00');
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $recent = finishedRun($this->site, $this->storage, 1);
    $old = finishedRun($this->site, $this->storage, 720);
    foreach (range(1, 12) as $month) {
        finishedRun($this->site, $this->storage, $month * 30);
    }

    SiteSettings::keep(['yearly' => 3]);
    expect($this->manager->prune($this->site->id, dryRun: true))->not->toContain($old->id);
    SiteSettings::keep(['yearly' => 0]);
    expect($this->manager->prune($this->site->id, dryRun: true))->toContain($old->id)->not->toContain($recent->id);
});

test('plans of an earlier version follow the standard, except where somebody chose other numbers', function (): void {
    $other = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'own.example']);
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $this->manager->plan($other, ['storage' => $this->storage->id]);
    SitePlan::query()->where('site_id', $this->site->id)->update(['yearly' => null]);
    SitePlan::query()->where('site_id', $other->id)->update(['daily' => 14, 'yearly' => 5]);
    Schema::table(SchemaManager::PLANS, fn ($table) => $table->dropColumn('own_retention'));
    Schema::drop(SchemaManager::SETTINGS);

    SchemaManager::forget();
    app(SchemaManager::class)->ensureInstalled();

    expect(SitePlan::query()->where('site_id', $this->site->id)->sole()->describe())->toBe('7 daily, 4 weekly, 12 monthly')
        ->and(SitePlan::query()->where('site_id', $other->id)->sole()->describe())->toBe('14 daily, 4 weekly, 12 monthly, 5 yearly');
});

test('a restore needs the domain typed, backs up the present state first and then replaces files and databases', function (): void {
    SSH::fake('started');
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $run = finishedRun($this->site, $this->storage, 2);

    $this->postJson("{$this->base}/runs/{$run->id}/restore", ['confirm' => 'wrong.example'])->assertStatus(422);
    expect(SiteRestore::query()->count())->toBe(0);

    $ssh = SSH::fake('started');
    $this->postJson("{$this->base}/runs/{$run->id}/restore", ['confirm' => 'shop.example', 'what' => 'all'])->assertOk()->assertJsonPath('status', 'waiting');

    $restore = SiteRestore::query()->firstOrFail();
    $safety = SiteRun::query()->where('trigger', SiteRun::BEFORE_RESTORE)->firstOrFail();

    // The backup of the present state runs first; nothing is restored before it is there.
    expect($restore->safety_run_id)->toBe($safety->id)->and($safety->refresh()->status)->toBe(SiteRun::RUNNING);
    $ssh->assertNotExecutedContains('rsync -a --delete');

    // A second restore of the same site is refused meanwhile.
    $this->postJson("{$this->base}/runs/{$run->id}/restore", ['confirm' => 'shop.example'])->assertStatus(422);

    SSH::fake(scriptState("STATUS=created\nSIZE=5000\nFILES=120", alive: false));
    $this->manager->poll();

    $ssh = SSH::fake('started');
    $this->manager->startWaiting();

    expect($restore->refresh()->status)->toBe(SiteRestore::RUNNING);

    foreach ([
        "aws s3 cp 's3://backups/{$run->path}' - --no-progress",
        'sudo tar -xf - -C "$R/stage"',
        'sudo rsync -a --checksum --delete "${PROTECT[@]}" "$R/stage/files/" "$SITE/"',
        "sudo chown -R -h 'shop':'shop' \"\$SITE\"",
        // An archive is only as trustworthy as its storage: no links where files and directories belong, and a
        // dump only under the name of a database.
        '! sudo test -L "$R/stage/$PART" || fail',
        "DATABASE_NAME='^[A-Za-z0-9_\$-]{1,64}\$'",
        '[[ "$DB" =~ $DATABASE_NAME ]] || fail',
        "gunzip -c '\$DUMP' | mysql '\$DB'",
    ] as $part) {
        $ssh->assertExecutedContains($part);
    }

    SSH::fake(scriptState("STATUS=restored\nFILES=120\nDATABASES=1", alive: false, log: '[10:00:00] Done'));
    $this->manager->poll();

    expect($restore->refresh())->status->toBe(SiteRestore::RESTORED)->message->toBeNull();
    $this->getJson("{$this->base}/restores/{$restore->id}")->assertOk()->assertJsonPath('status', 'restored');
});

test('nothing is restored when the backup of the present state fails', function (): void {
    SSH::fake('started');
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $restore = $this->manager->restore(finishedRun($this->site, $this->storage, 2));
    $this->manager->startWaiting();

    SSH::fake(scriptState("STATUS=failed\nMESSAGE=The archive could not be sent to the storage.", alive: false));
    $this->manager->poll();
    $ssh = SSH::fake('started');
    $this->manager->startWaiting();

    expect($restore->refresh())->status->toBe(SiteRestore::FAILED)->message->toContain('nothing was restored');
    $ssh->assertNotExecutedContains('rsync -a --delete');
});

test('the clock of the plugin runs every minute', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'site-backups:tick'));

    expect($events)->not->toBeEmpty()->and($events->first()->expression)->toBe('* * * * *');
});
