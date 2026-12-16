<?php

use App\Facades\SSH;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\SiteBackupPageController;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Middleware\InjectBackupsPage;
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

test('vito pages load the script that shows the backups on vito\'s backups pages, also the sign-in page', function (): void {
    $this->get('/servers')->assertOk()
        ->assertSee(InjectBackupsPage::MARKER, false)
        ->assertSee(SiteBackupPageController::asset('backups.js'), false)
        ->assertInertia(fn ($page) => $page->component('servers/index'));

    // The plugin's own page does not load it: it runs inside the frame.
    $this->get('/site-backups?embed=1')->assertOk()->assertDontSee(InjectBackupsPage::MARKER, false)->assertSee('own backups of single databases', false);

    auth()->logout();

    $this->get('/login')->assertOk()->assertSee(InjectBackupsPage::MARKER, false);

    $response = $this->get(SiteBackupPageController::asset('backups.js'))->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('text/javascript');
    $this->get('/site-backups/assets/0123456789/..%2FPlugin.php')->assertNotFound();
});

test('inside the backups page of a server only that server is shown, and forms come back to the same view', function (): void {
    SSH::fake('started');
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'other-server']);
    Site::factory()->create(['server_id' => $other->id, 'domain' => 'elsewhere.example']);

    $this->get('/site-backups')->assertOk()->assertSee('shop.example')->assertSee('elsewhere.example');
    $this->get("/site-backups?embed=1&server={$this->server->id}")->assertOk()->assertSee('shop.example')->assertDontSee('elsewhere.example')
        ->assertSee("/site-backups/servers/{$this->server->id}/enable?embed=1&amp;server={$this->server->id}", false);

    $this->post("/site-backups/servers/{$this->server->id}/enable?embed=1&server={$this->server->id}", ['storage' => $this->storage->id])
        ->assertRedirect("/site-backups?embed=1&server={$this->server->id}");
});

test('the archive of a backup is downloaded through a signed link of the storage, by those who may change the server', function (): void {
    $run = backupOnPage($this->site, $this->storage);

    $this->get('/site-backups')->assertOk()->assertSee("/site-backups/runs/{$run->id}/download", false);

    $location = $this->get("/site-backups/runs/{$run->id}/download")->assertRedirect()->headers->get('Location');

    expect($location)->toContain('s3.example.test')->toContain('vito/site-backups/x/0.tar.gz')->toContain('X-Amz-Signature=')->toContain('X-Amz-Expires=3600')
        ->toContain(rawurlencode('attachment; filename="0.tar.gz"'))
        // The secret itself is never part of the link.
        ->not->toContain('s3cr3t');

    // A backup of a server of somebody else is not found.
    $stranger = Server::factory()->create(['user_id' => User::factory()->create()->id, 'project_id' => Project::factory()->create()->id]);
    $foreign = backupOnPage(Site::factory()->create(['server_id' => $stranger->id, 'domain' => 'foreign.example']), $this->storage);
    $this->get("/site-backups/runs/{$foreign->id}/download")->assertNotFound();
});

test('how long backups are kept is set on the page, for all sites by an admin and for one site', function (): void {
    $this->user->update(['is_admin' => true]);
    $this->post("/site-backups/servers/{$this->server->id}/enable", ['storage' => $this->storage->id]);
    $plan = fn (): SitePlan => SitePlan::query()->where('site_id', $this->site->id)->sole();

    $this->get('/site-backups')->assertOk()->assertSee('How long backups are kept')->assertSee('Keeps 7 daily, 4 weekly, 12 monthly')->assertSee('name="yearly"', false)->assertDontSee('Back to the standard');

    $this->post('/site-backups/retention?embed=1', ['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => 2])->assertRedirect('/site-backups?embed=1');
    expect($plan()->describe())->toBe('7 daily, 4 weekly, 12 monthly, 2 yearly');

    $this->post("/site-backups/sites/{$this->site->id}/plan", ['daily' => 3, 'weekly' => 0, 'monthly' => 1, 'yearly' => 0])->assertRedirect('/site-backups');
    expect($plan()->describe())->toBe('3 daily, 1 monthly')->and($plan()->enabled)->toBeTrue();
    $this->get('/site-backups')->assertOk()->assertSee('(own numbers)')->assertSee('Back to the standard');

    $this->post("/site-backups/sites/{$this->site->id}/plan", ['own_retention' => 0])->assertRedirect();
    expect($plan()->describe())->toBe('7 daily, 4 weekly, 12 monthly, 2 yearly');

    $this->user->update(['is_admin' => false]);
    $this->post('/site-backups/retention', ['daily' => 1, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0])->assertForbidden();
    $this->get('/site-backups')->assertOk()->assertDontSee('action="'.url('/site-backups/retention').'"', false);
});
