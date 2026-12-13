<?php

use App\Facades\SSH;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    Queue::fake();
    Notification::fake();
    $this->actingAs($this->user);

    $this->site->update(['path' => '/home/shop/shop.example', 'user' => 'shop', 'domain' => 'shop.example']);
    $this->storage = StorageProvider::factory()->create(['user_id' => $this->user->id, 'provider' => 's3', 'profile' => 'offsite',
        'credentials' => ['key' => 'AKIAKEY', 'secret' => 's3cr3t', 'region' => 'eu-central-1', 'bucket' => 'backups', 'api_url' => 'https://s3.example.test', 'path' => 'vito']]);
});

function backupOnPage(Site $site, StorageProvider $storage): SiteRun
{
    return SiteRun::query()->create(['site_id' => $site->id, 'server_id' => $site->server_id, 'storage_id' => $storage->id, 'domain' => $site->domain, 'status' => SiteRun::CREATED, 'trigger' => SiteRun::SCHEDULE, 'path' => 'vito/site-backups/x/0.tar.gz', 'size' => 1000, 'files' => 10, 'finished_at' => now()]);
}

test('the page lists every site with its backups and starts a backup or a restore', function (): void {
    SSH::fake('started');
    $this->get('/site-backups')->assertOk()->assertSee('shop.example')->assertSee('No backup')->assertSee('Back them up');

    $this->post("/site-backups/servers/{$this->server->id}/enable", ['storage' => $this->storage->id])->assertRedirect('/site-backups');
    expect(SitePlan::query()->where('site_id', $this->site->id)->value('enabled'))->toBeTrue();

    $run = backupOnPage($this->site, $this->storage);
    $this->get('/site-backups')->assertOk()->assertSee('Backed up')->assertSee('10 files')->assertSee('Restore');

    $this->post("/site-backups/sites/{$this->site->id}/run")->assertRedirect('/site-backups');
    expect(SiteRun::query()->where('trigger', SiteRun::MANUAL)->value('status'))->toBe(SiteRun::RUNNING);

    // Without the domain typed nothing is restored.
    $this->post("/site-backups/runs/{$run->id}/restore", ['what' => 'files', 'confirm' => 'shop'])->assertRedirect('/site-backups');
    expect(SiteRestore::query()->count())->toBe(0);

    $this->post("/site-backups/runs/{$run->id}/restore", ['what' => 'files', 'confirm' => 'shop.example'])->assertRedirect('/site-backups');
    expect(SiteRestore::query()->value('what'))->toBe('files');
});

test('sites of other projects cannot be backed up or restored from the page', function (): void {
    $stranger = Server::factory()->create(['user_id' => User::factory()->create()->id, 'project_id' => Project::factory()->create()->id]);
    $foreign = Site::factory()->create(['server_id' => $stranger->id, 'domain' => 'foreign.example']);
    $this->get('/site-backups')->assertOk()->assertDontSee('foreign.example');
    $this->post("/site-backups/sites/{$foreign->id}/run")->assertNotFound();
    $this->post("/site-backups/servers/{$stranger->id}/enable", ['storage' => $this->storage->id])->assertNotFound();
});
