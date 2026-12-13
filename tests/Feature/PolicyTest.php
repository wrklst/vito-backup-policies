<?php

use App\Enums\BackupFileStatus;
use App\Enums\BackupStatus;
use App\Jobs\Backup\DeleteJob;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Database;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\StorageProvider;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Console\PruneCommand;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\BackupPolicy;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Plugin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->site->update(['path' => '/home/shop/shop.example', 'user' => 'shop']);
    $this->database = Database::factory()->create(['server_id' => $this->server->id, 'name' => 'shop']);
    $this->storage = StorageProvider::factory()->create(['user_id' => $this->user->id, 'provider' => 'local', 'credentials' => ['path' => '/backups']]);
    $this->base = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/backup-policies";
});

/**
 * A finished backup file of the backup, taken the given number of days ago.
 */
function backupFile(Backup $backup, int $daysAgo, BackupFileStatus $status = BackupFileStatus::CREATED): BackupFile
{
    // Created without events, so Vito's own pruning stays out of the picture.
    return BackupFile::withoutEvents(function () use ($backup, $daysAgo, $status): BackupFile {
        $file = BackupFile::factory()->create(['backup_id' => $backup->id, 'status' => $status]);
        $file->forceFill(['created_at' => now()->subDays($daysAgo)->setTime(2, 0)])->save();

        return $file;
    });
}

test('a site gets a backup of its files and one of its database, taken daily and at once, with the policy', function (): void {
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id])
        ->assertOk()
        ->assertJsonCount(2, 'backups')
        ->assertJsonPath('backups.0.type', 'file')->assertJsonPath('backups.0.created', true)
        ->assertJsonPath('backups.1.type', 'database')
        ->assertJsonPath('backups.0.keeps', '7 daily, 4 weekly, 12 monthly, one of every year');

    $file = Backup::query()->where('type', 'file')->sole();
    $database = Backup::query()->where('type', 'database')->sole();

    expect($file)->path->toBe('/home/shop/shop.example')->storage_id->toBe($this->storage->id)->keep_backups->toBe(BackupPolicy::VITO_KEEPS)
        ->and($database->database_id)->toBe($this->database->id)
        // Once a day, the files half an hour after the database.
        ->and($database->interval)->toMatch('/^\d+ \d+ \* \* \*$/')
        ->and($file->interval)->not->toBe($database->interval)
        // Vito takes the first backup right away.
        ->and(BackupFile::query()->count())->toBe(2)
        ->and(BackupPolicy::query()->where('site_id', $this->site->id)->count())->toBe(2);

    // Asking again changes the policy and creates nothing twice.
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id, 'daily' => 14, 'yearly' => 5, 'time' => '03:15'])
        ->assertOk()->assertJsonPath('backups.0.created', false)->assertJsonPath('backups.0.keeps', '14 daily, 4 weekly, 12 monthly, 5 yearly');

    expect(Backup::query()->count())->toBe(2)->and(BackupFile::query()->count())->toBe(2);
});

test('the time of day can be chosen and the database can be named', function (): void {
    Database::factory()->create(['server_id' => $this->server->id, 'name' => 'legacy_db']);

    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id, 'time' => '23:45', 'database' => 'legacy_db'])->assertOk();

    expect(Backup::query()->where('type', 'database')->sole())->interval->toBe('45 23 * * *')->database->name->toBe('legacy_db')
        ->and(Backup::query()->where('type', 'file')->sole()->interval)->toBe('15 0 * * *');
});

test('a site whose database vito does not know gets its files backed up and says so', function (): void {
    $this->database->delete();

    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id])
        ->assertOk()->assertJsonCount(1, 'backups')->assertJsonPath('notes.0', 'No database named shop is known to Vito on this server, so only the files are backed up.');
});

test('an existing backup is put under a policy and vito no longer deletes by its own number', function (): void {
    $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'database_id' => $this->database->id, 'keep_backups' => 3]);

    $this->putJson("{$this->base}/backups/{$backup->id}", ['daily' => 7, 'weekly' => 4, 'monthly' => 12])->assertOk()->assertJsonPath('keeps', '7 daily, 4 weekly, 12 monthly, one of every year');

    expect($backup->refresh()->keep_backups)->toBe(BackupPolicy::VITO_KEEPS)
        ->and(BackupPolicy::query()->where('backup_id', $backup->id)->sole())->monthly->toBe(12)->yearly->toBeNull();

    // The site of the site's own backups takes the existing one over as well.
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id])->assertOk();

    expect(Backup::query()->where('type', 'database')->count())->toBe(1);
});

test('pruning deletes through vito what the policy no longer keeps, and only finished archives', function (): void {
    $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'database_id' => $this->database->id, 'keep_backups' => BackupPolicy::VITO_KEEPS]);
    BackupPolicy::query()->create(['backup_id' => $backup->id, 'daily' => 2, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0]);

    $newest = backupFile($backup, 0);
    $yesterday = backupFile($backup, 1);
    $old = backupFile($backup, 2);
    $older = backupFile($backup, 30);
    $running = backupFile($backup, 40, BackupFileStatus::CREATING);
    $failed = backupFile($backup, 50, BackupFileStatus::FAILED);

    // First only a look.
    $this->postJson("{$this->base}/prune", ['dry_run' => true])->assertOk()->assertJsonPath('data.0.kept', 2)->assertJsonPath('data.0.deleted', [$old->id, $older->id]);
    expect($old->refresh()->status)->toBe(BackupFileStatus::CREATED);

    app(Kernel::class)->registerCommand(app(PruneCommand::class));
    $this->artisan('backup-policies:prune')->assertSuccessful();

    expect($newest->refresh()->status)->toBe(BackupFileStatus::CREATED)
        ->and($yesterday->refresh()->status)->toBe(BackupFileStatus::CREATED)
        ->and($old->refresh()->status)->toBe(BackupFileStatus::DELETING)
        ->and($older->refresh()->status)->toBe(BackupFileStatus::DELETING)
        ->and($running->refresh()->status)->toBe(BackupFileStatus::CREATING)
        ->and($failed->refresh()->status)->toBe(BackupFileStatus::FAILED);
});

test('a number lowered in vito is raised again, so vito does not delete what the policy keeps', function (): void {
    $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'database_id' => $this->database->id, 'keep_backups' => 2]);
    BackupPolicy::query()->create(['backup_id' => $backup->id, 'daily' => 7, 'weekly' => 4, 'monthly' => 12]);

    app(Kernel::class)->registerCommand(app(PruneCommand::class));
    $this->artisan('backup-policies:prune')->assertSuccessful();

    expect($backup->refresh()->keep_backups)->toBe(BackupPolicy::VITO_KEEPS);
});

test('the policy of a backup that was deleted in vito goes with it', function (): void {
    BackupPolicy::query()->create(['backup_id' => 999999, 'daily' => 7, 'weekly' => 4, 'monthly' => 12]);

    app(Kernel::class)->registerCommand(app(PruneCommand::class));
    $this->artisan('backup-policies:prune')->assertSuccessful();

    expect(BackupPolicy::query()->count())->toBe(0);
});

test('the backups of a server are listed with their policy', function (): void {
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id])->assertOk();
    $manual = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'type' => 'file', 'path' => '/home/other']);

    $this->getJson($this->base)->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.policy.daily', 7)->assertJsonPath('data.0.site', $this->site->id)
        ->assertJsonPath('data.2.id', $manual->id)->assertJsonPath('data.2.policy', null);
});

test('it takes a token that may write, a server of the project and somebody who may manage its backups', function (): void {
    Sanctum::actingAs($this->user, ['read']);
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id])->assertForbidden();
    $this->getJson($this->base)->assertOk();

    Sanctum::actingAs($this->user, ['read', 'write']);
    $other = Project::factory()->create();
    expect($this->postJson("/api/projects/{$other->id}/servers/{$this->server->id}/backup-policies/sites/{$this->site->id}", ['storage' => $this->storage->id])->status())->toBeIn([403, 404]);

    $elsewhere = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    $this->postJson("/api/projects/{$this->server->project_id}/servers/{$elsewhere->id}/backup-policies/sites/{$this->site->id}", ['storage' => $this->storage->id])->assertNotFound();

    Sanctum::actingAs(User::factory()->create(), ['read', 'write']);
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id])->assertStatus(403);

    expect(Backup::query()->count())->toBe(0);
});

test('a storage provider of somebody else and nonsense are refused', function (): void {
    $foreign = StorageProvider::factory()->create(['provider' => 'local', 'credentials' => ['path' => '/x']]);

    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $foreign->id])->assertStatus(403);
    $this->postJson("{$this->base}/sites/{$this->site->id}", [])->assertStatus(422);
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id, 'daily' => 0])->assertStatus(422);
    $this->postJson("{$this->base}/sites/{$this->site->id}", ['storage' => $this->storage->id, 'time' => '25:00'])->assertStatus(422);

    expect(Backup::query()->count())->toBe(0);
});

test('the plugin starts twice and without its table, and vito keeps answering', function (): void {
    (new Plugin)->boot();
    Schema::dropIfExists(SchemaManager::TABLE);
    SchemaManager::forget();

    $this->getJson($this->base)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/projects/{$this->server->project_id}/servers")->assertOk();
});

test('pruning runs every hour', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'backup-policies:prune'));

    expect($events)->not->toBeEmpty()->and($events->first()->expression)->toBe('23 * * * *');
});

test('a backup can be taken now, the reason of a failed run is told, and no second run is started beside a running one', function (): void {
    $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'database_id' => $this->database->id]);
    $failed = backupFile($backup, 0, BackupFileStatus::FAILED);
    $failed->forceFill(['message' => 'upload failed: could not connect'])->save();

    $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.last_file.status', 'failed')->assertJsonPath('data.0.last_file.message', 'upload failed: could not connect');

    // What the server said is told as well, from the log that names the archive of this run, without secrets.
    ServerLog::log($this->server, 'compress-other', "Archive path: /home/vito/another-archive.tar.gz\ntar: Exiting with failure status");
    ServerLog::log($this->server, 'compress', "Archive path: /home/vito/{$failed->name}.tar.gz\nexport AWS_SECRET_ACCESS_KEY=abc123\ntar: site/wp-content/cache/x: file changed as we read it");

    $log = $this->getJson($this->base)->assertOk()->json('data.0.last_file.log');

    expect($log)->toContain('file changed as we read it')->toContain($failed->name)->not->toContain('abc123')->not->toContain('another-archive');

    $this->postJson("{$this->base}/backups/{$backup->id}/run")->assertOk()->assertJsonPath('started', true);

    expect($backup->files()->where('status', BackupFileStatus::CREATING)->count())->toBe(1);

    $this->postJson("{$this->base}/backups/{$backup->id}/run")->assertStatus(409)->assertJsonPath('started', false);

    expect($backup->files()->count())->toBe(2);
});

test('one of vito\'s own backups is deleted with its files and its policy, but not while it is being taken', function (): void {
    $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'database_id' => $this->database->id]);
    BackupPolicy::query()->create(['backup_id' => $backup->id, 'site_id' => $this->site->id]);
    $running = backupFile($backup, 0, BackupFileStatus::CREATING);

    $this->deleteJson("{$this->base}/backups/{$backup->id}")->assertStatus(409)->assertJsonPath('deleted', false);
    expect(BackupPolicy::query()->where('backup_id', $backup->id)->exists())->toBeTrue();

    $running->forceFill(['status' => BackupFileStatus::CREATED])->save();
    $this->deleteJson("{$this->base}/backups/{$backup->id}")->assertOk()->assertJsonPath('deleted', true)->assertJsonPath('files', 1);

    expect(BackupPolicy::query()->where('backup_id', $backup->id)->exists())->toBeFalse()
        ->and($backup->refresh()->status)->toBe(BackupStatus::DELETING);
    Queue::assertPushed(DeleteJob::class);
});

test('auto deployment of a site is switched over the api, and only for a site that comes from a repository', function (): void {
    $address = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/sites/{$this->site->id}/auto-deployment";
    $this->site->update(['source_control_id' => null]);

    $this->putJson($address, ['enabled' => true])->assertStatus(422);

    // A site of another server is not found under this one.
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    $this->putJson("/api/projects/{$this->server->project_id}/servers/{$other->id}/sites/{$this->site->id}/auto-deployment")->assertNotFound();
});
