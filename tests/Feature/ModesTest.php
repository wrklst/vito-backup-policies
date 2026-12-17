<?php

// The scripts of the backup modes, run for real with bash against a site in a temporary directory.
//
// Nothing here talks to a server. sudo, MySQL, Docker and the package manager are replaced by stand-ins in front of
// the PATH; everything else (cp, rsync, tar, find, realpath) is the real thing, as on a server. Those are the GNU
// tools of Linux; where they are missing (macOS) the tests are skipped and run in CI.

use App\Models\GitHook;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Plugin;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Manager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Modes;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Scripts;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites\Target;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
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

    $this->root = sys_get_temp_dir().'/site-backup-modes-'.bin2hex(random_bytes(5));
    $this->siteDir = "{$this->root}/home/shop/shop.example";
    foreach (['store', 'work', 'docker/c', 'docker/digests', 'docker/volumes', 'bin', 'home/shop/shop.example'] as $directory) {
        File::ensureDirectoryExists("{$this->root}/{$directory}");
    }
    $this->site->update(['path' => $this->siteDir, 'user' => 'shop', 'domain' => 'shop.example', 'repository' => null]);
    $this->storage = StorageProvider::factory()->create(['user_id' => $this->user->id, 'provider' => 'local', 'credentials' => ['path' => "{$this->root}/store"]]);
    $this->manager = app(Manager::class);
    $this->databases = '';

    $stubs = [
        'sudo' => 'exec "$@"',
        // The scripts hand some pipelines to sh with pipefail, which the dash of older runners does not know.
        'sh' => 'exec bash "$@"',
        'apt-get' => 'exit 0',
        'systemctl' => 'exit 0',
        'chown' => 'exit 0',
        'mysqldump' => 'echo "-- MySQL dump of $*"; echo "-- Dump completed"',
        'mysql' => <<<'BASH'
            echo "mysql $*" >> "$VD/mysql.calls"
            case "$*" in
                *schema_name*) n=$(echo "$*" | sed -n "s/.*schema_name = '\([^']*\)'.*/\1/p"); case " $VD_DBS " in *" $n "*) echo 1 ;; *) echo 0 ;; esac ;;
                *information_schema.tables*) echo 3 ;;
                *-e*) ;;
                *) cat > "$VD/mysql.imported" ;;
            esac
            BASH,
        'docker' => <<<'BASH'
            D="$VD/docker"
            echo "docker $*" >> "$D/calls"
            field() { cat "$D/c/$1/$2" 2> /dev/null; }
            case "$1" in
                ps)
                    if [[ "$*" == *--filter* ]]; then
                        p=$(echo "$*" | sed -n 's/.*compose.project=\([^ ]*\).*/\1/p'); s=$(echo "$*" | sed -n 's/.*compose.service=\([^ ]*\).*/\1/p')
                        for c in $(ls "$D/c"); do [ "$(field "$c" project)" = "$p" ] && [ "$(field "$c" service)" = "$s" ] && echo "$c"; done
                    else
                        ls "$D/c"
                    fi ;;
                inspect)
                    case "$3" in
                        *working_dir*) field "$4" wd ;;
                        '{{.Name}}') echo "/$(field "$4" name)" ;;
                        *Config.Image*) field "$4" image ;;
                        *'compose.project"'*) field "$4" project ;;
                        *'compose.service"'*) field "$4" service ;;
                        *Running*) field "$4" running ;;
                        *Mounts*) field "$4" mounts ;;
                        '{{.Image}}') field "$4" imageid ;;
                    esac ;;
                image) if [ "$3" = -f ]; then cat "$D/digests/$5" 2> /dev/null || exit 1; else [ -f "$D/loaded" ] || exit 1; fi ;;
                exec)
                    if [ "$2" = -i ]; then cat > "$D/imported"; else
                        case "$*" in *pg_dumpall*) printf -- '-- dump\n--\n-- PostgreSQL database cluster dump complete\n--\n' ;; esac
                    fi ;;
                save) echo "an image" > "$4" ;;
                load) touch "$D/loaded" ;;
                logs) echo 'PostgreSQL init process complete; ready for start up.' ;;
                volume) if [ "$2" = inspect ]; then if [ "$3" = -f ]; then cat "$D/volumes/$5"; else [ -f "$D/volumes/$3" ] || exit 1; fi; fi ;;
            esac
            exit 0
            BASH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents("{$this->root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->root}/bin/{$name}", 0755);
    }

    // Run a script of the plugin as the server would, with its working directory below the temporary one.
    $this->run = function (string $script, string $directory): array {
        $local = "{$this->root}/work/".basename($directory);
        File::ensureDirectoryExists($local);
        $script = str_replace($directory, $local, $script);
        file_put_contents("{$local}/run.sh", $script);
        $env = ['PATH' => "{$this->root}/bin:/usr/bin:/bin", 'HOME' => $this->root, 'VD' => $this->root, 'VD_DBS' => $this->databases];
        exec('env -i '.implode(' ', array_map(fn (string $key, string $value): string => $key.'='.escapeshellarg($value), array_keys($env), $env)).' bash '.escapeshellarg("{$local}/run.sh").' 2>&1', $output, $code);

        return ['status' => Scripts::status((string) @file_get_contents("{$local}/status")), 'log' => (string) @file_get_contents("{$local}/log").implode("\n", $output)];
    };

    // Take a backup of the site and unpack what reached the storage.
    $this->backup = function (array $plan): array {
        $plan = $this->manager->plan($this->site->refresh(), ['storage' => $this->storage->id, ...$plan], true);
        $run = $this->manager->queue($this->site);
        $result = ($this->run)(Scripts::backup($run, $this->site, $plan->refresh(), Target::for($this->storage), $plan->databases ?? [], $plan->databases === null ? ['shop'] : [], '{"domain": "shop.example"}'), $run->workDirectory());
        expect($result['status']['status'])->toBe('created', $result['log']);
        $run->forceFill(['status' => SiteRun::CREATED, 'mode' => $result['status']['mode']])->save();

        $unpacked = "{$this->root}/unpacked-{$run->id}";
        File::ensureDirectoryExists($unpacked);
        exec('tar -xzf '.escapeshellarg("{$this->root}/store/{$run->path}").' -C '.escapeshellarg($unpacked));

        return ['run' => $run, 'dir' => $unpacked, 'contents' => (string) file_get_contents("{$unpacked}/contents"), 'log' => $result['log']];
    };

    $this->restore = function (SiteRun $run, string $what): array {
        $restore = SiteRestore::query()->create(['run_id' => $run->id, 'site_id' => $this->site->id, 'server_id' => $this->server->id, 'what' => $what, 'status' => SiteRestore::RUNNING]);
        $result = ($this->run)(Scripts::restore($restore, $run, $this->site, Target::for($this->storage)), $restore->workDirectory());
        expect($result['status']['status'])->toBe('restored', $result['log']);

        return $result;
    };

    $this->write = function (string $path, string $content = 'x'): void {
        File::ensureDirectoryExists(dirname("{$this->siteDir}/{$path}"));
        file_put_contents("{$this->siteDir}/{$path}", $content);
    };
});

afterEach(fn () => File::deleteDirectory($this->root));

function gnuTools(): void
{
    exec('cp --version 2>/dev/null && realpath -m /a/b 2>/dev/null', $output, $code);

    if ($code !== 0) {
        test()->markTestSkipped('The scripts need the GNU tools of Linux; they run in CI.');
    }
}

test('a laravel site deployed from its repository keeps storage, .env and what its releases share, and gets only those back', function (): void {
    gnuTools();
    // Forge's layout: releases with links into what they share.
    ($this->write)('source/.env', "APP_NAME=shop\nDB_CONNECTION=mysql\nDB_DATABASE=\"shop_app\"\n");
    ($this->write)('source/storage/app/invoice.pdf', 'invoice');
    ($this->write)('releases/1/artisan');
    ($this->write)('releases/1/vendor/package/code.php');
    symlink("{$this->siteDir}/source/.env", "{$this->siteDir}/releases/1/.env");
    symlink("{$this->siteDir}/source/storage", "{$this->siteDir}/releases/1/storage");
    symlink("{$this->siteDir}/releases/1", "{$this->siteDir}/current");
    // A folder the releases share that is neither storage nor .env.
    ($this->write)('videos/intro.mp4', 'video');
    File::ensureDirectoryExists("{$this->siteDir}/releases/1/public");
    symlink('../../../videos', "{$this->siteDir}/releases/1/public/videos");
    // artisan storage:link: a part inside a part is taken once, with the one around it.
    ($this->write)('source/storage/app/public/logo.png', 'logo');
    symlink('../../../source/storage/app/public', "{$this->siteDir}/releases/1/public/storage");
    $this->site->update(['repository' => 'shop/app']);
    GitHook::factory()->create(['site_id' => $this->site->id]);
    $this->databases = 'shop_app';

    $backup = ($this->backup)([]);

    expect($backup['contents'])->toContain('MODE=laravel')->toContain('FILESET=parts')->toContain('PART=source/.env')->toContain('PART=source/storage')->toContain('PART=videos')->toContain('DB=shop_app:')
        ->not->toContain('PART=releases')->not->toContain('PART=source/storage/app/public')
        ->and(file_get_contents("{$backup['dir']}/files/source/storage/app/public/logo.png"))->toBe('logo')
        ->and(file_exists("{$backup['dir']}/files/source/storage/app/public/public"))->toBeFalse()
        ->and($backup['run']->mode)->toBe('laravel')
        ->and(file_get_contents("{$backup['dir']}/files/source/storage/app/invoice.pdf"))->toBe('invoice')
        ->and(is_dir("{$backup['dir']}/files/releases"))->toBeFalse()
        ->and(file_exists("{$backup['dir']}/database/shop_app.sql.gz"))->toBeTrue();

    // Gone on the site: storage and .env come back, the code of the release is not touched.
    unlink("{$this->siteDir}/source/.env");
    file_put_contents("{$this->siteDir}/source/storage/app/invoice.pdf", 'changed');
    ($this->write)('releases/1/new-code.php');

    ($this->restore)($backup['run'], 'files');

    expect(file_get_contents("{$this->siteDir}/source/.env"))->toContain('DB_DATABASE')
        ->and(file_get_contents("{$this->siteDir}/source/storage/app/invoice.pdf"))->toBe('invoice')
        ->and(file_exists("{$this->siteDir}/releases/1/new-code.php"))->toBeTrue();
});

test('a laravel site that is not deployed keeps all its files but node_modules, and a restore leaves those alone', function (): void {
    gnuTools();
    ($this->write)('artisan');
    ($this->write)('.env', 'DB_DATABASE=shop');
    ($this->write)('app/Models/Order.php', 'order');
    ($this->write)('node_modules/left-pad/index.js');
    ($this->write)('resources/js/node_modules/deep/index.js');

    $backup = ($this->backup)([]);

    expect($backup['contents'])->toContain('MODE=laravel')->toContain('FILESET=whole')->toContain('EXCLUDE=node_modules')->toContain('EXCLUDE=resources/js/node_modules')
        ->and(file_exists("{$backup['dir']}/files/app/Models/Order.php"))->toBeTrue()
        ->and(is_dir("{$backup['dir']}/files/node_modules"))->toBeFalse();

    unlink("{$this->siteDir}/app/Models/Order.php");
    ($this->restore)($backup['run'], 'files');

    expect(file_get_contents("{$this->siteDir}/app/Models/Order.php"))->toBe('order')->and(file_exists("{$this->siteDir}/node_modules/left-pad/index.js"))->toBeTrue();
});

test('a wordpress site is found by its wp-config.php and keeps everything but its caches', function (): void {
    gnuTools();
    ($this->write)('public/wp-config.php', "<?php\ndefine( 'DB_NAME', 'shop_wp' );\n");
    ($this->write)('public/wp-content/uploads/2026/photo.jpg');
    ($this->write)('public/wp-content/cache/page.html');
    $this->databases = 'shop_wp';

    $backup = ($this->backup)([]);

    expect($backup['contents'])->toContain('MODE=wordpress')->toContain('EXCLUDE=public/wp-content/cache')->toContain('DB=shop_wp:')
        ->and(file_exists("{$backup['dir']}/files/public/wp-content/uploads/2026/photo.jpg"))->toBeTrue()
        ->and(is_dir("{$backup['dir']}/files/public/wp-content/cache"))->toBeFalse();
});

test('a docker site keeps its compose files, its volumes, dumps of its databases and images no registry has', function (): void {
    gnuTools();
    $docker = "{$this->root}/docker";
    ($this->write)('helpdesk/compose.yml', 'services: {}');
    ($this->write)('helpdesk/.env', 'SECRET=1');
    File::ensureDirectoryExists("{$this->root}/volumes/storage");
    File::ensureDirectoryExists("{$this->root}/volumes/db");
    file_put_contents("{$this->root}/volumes/storage/upload.png", 'upload');
    file_put_contents("{$this->root}/volumes/db/PG_VERSION", '17');
    file_put_contents("{$docker}/volumes/helpdesk_storage", "{$this->root}/volumes/storage");
    file_put_contents("{$docker}/volumes/helpdesk_db", "{$this->root}/volumes/db");

    $container = function (string $id, array $fields) use ($docker): void {
        File::ensureDirectoryExists("{$docker}/c/{$id}");
        foreach ($fields as $field => $value) {
            file_put_contents("{$docker}/c/{$id}/{$field}", $value."\n");
        }
    };
    $container('aaa', ['name' => 'helpdesk-web-1', 'image' => 'helpdesk-local:latest', 'project' => 'helpdesk', 'service' => 'web', 'running' => 'true', 'wd' => "{$this->siteDir}/helpdesk",
        'imageid' => 'sha256:local', 'mounts' => "volume|helpdesk_storage|{$this->root}/volumes/storage"]);
    $container('bbb', ['name' => 'helpdesk-db-1', 'image' => 'postgres:17', 'project' => 'helpdesk', 'service' => 'db', 'running' => 'true', 'wd' => "{$this->siteDir}/helpdesk",
        'imageid' => 'sha256:postgres', 'mounts' => "volume|helpdesk_db|{$this->root}/volumes/db"]);
    // A container of another site is none of this one's business.
    $container('ccc', ['name' => 'other-app-1', 'image' => 'other:1', 'project' => 'other', 'service' => 'app', 'running' => 'true', 'wd' => '/home/other/other.example', 'imageid' => 'sha256:other', 'mounts' => '']);
    file_put_contents("{$docker}/digests/sha256:local", '0');
    file_put_contents("{$docker}/digests/sha256:postgres", '1');

    $backup = ($this->backup)([]);

    expect($backup['contents'])->toContain('MODE=docker')->toContain('PROJECT=helpdesk')->toContain('VOLUME=helpdesk_storage:helpdesk')
        ->toContain('DOCKER_DB=helpdesk-db-1:postgres:helpdesk:db:')->toContain('DATA=helpdesk-db-1:volume:helpdesk_db')->toContain('IMAGE=1:helpdesk-local:latest')
        ->not->toContain('other')
        ->and(file_get_contents("{$backup['dir']}/files/helpdesk/.env"))->toBe('SECRET=1')
        ->and(file_get_contents("{$backup['dir']}/docker/volumes/helpdesk_storage/upload.png"))->toBe('upload')
        ->and(gzdecode((string) file_get_contents("{$backup['dir']}/docker/dumps/helpdesk-db-1.sql.gz")))->toContain('cluster dump complete')
        // The files of a database that runs are not copied; its dump stands for them. Pulled images are a cache.
        ->and(is_dir("{$backup['dir']}/docker/volumes/helpdesk_db"))->toBeFalse()
        ->and(file_exists("{$backup['dir']}/docker/images/1.tar"))->toBeTrue()
        ->and(glob("{$backup['dir']}/docker/images/*"))->toHaveCount(1);

    file_put_contents("{$this->root}/volumes/storage/upload.png", 'broken');
    file_put_contents("{$this->root}/volumes/db/PG_VERSION", 'broken');
    @unlink("{$docker}/calls");

    ($this->restore)($backup['run'], 'all');

    $calls = (string) file_get_contents("{$docker}/calls");
    expect(file_get_contents("{$this->root}/volumes/storage/upload.png"))->toBe('upload')
        // The database started on empty data and was filled from its dump; its old data is gone after that worked.
        ->and(file_get_contents("{$docker}/imported"))->toContain('cluster dump complete')
        ->and(file_exists("{$this->root}/volumes/db/PG_VERSION"))->toBeFalse()
        ->and(file_exists("{$this->root}/volumes/db.before-restore"))->toBeFalse()
        ->and(file_exists("{$docker}/loaded"))->toBeTrue()
        ->and($calls)->toContain('docker compose -p helpdesk stop')->toContain('docker start bbb')->toContain('docker compose -p helpdesk start')
        ->and(strpos($calls, 'compose -p helpdesk stop'))->toBeLessThan(strpos($calls, 'compose -p helpdesk start'));
});

test('only what is listed: files and folders inside and outside the site, and databases, and they come back', function (): void {
    gnuTools();
    ($this->write)('uploads/a.txt', 'a');
    ($this->write)('code/index.php');
    File::ensureDirectoryExists("{$this->root}/etc/nginx");
    file_put_contents("{$this->root}/etc/nginx/extra.conf", 'gzip on;');
    $this->databases = 'shop_extra';

    $backup = ($this->backup)(['mode' => Modes::CUSTOM, 'paths' => ['uploads', "{$this->root}/etc/nginx/extra.conf", 'missing'], 'databases' => ['shop_extra']]);

    expect($backup['contents'])->toContain('MODE=custom')->toContain('FILESET=parts')->toContain('PART=uploads')->toContain("EXTRA=1:{$this->root}/etc/nginx/extra.conf")->toContain('DB=shop_extra:')
        ->and(is_dir("{$backup['dir']}/files/code"))->toBeFalse()
        ->and($backup['log'])->toContain('Not there, left out: missing');

    unlink("{$this->root}/etc/nginx/extra.conf");
    unlink("{$this->siteDir}/uploads/a.txt");
    ($this->restore)($backup['run'], 'files');

    expect(file_get_contents("{$this->root}/etc/nginx/extra.conf"))->toBe('gzip on;')->and(file_get_contents("{$this->siteDir}/uploads/a.txt"))->toBe('a');
});

test('files listed by hand are added in every mode', function (): void {
    gnuTools();
    ($this->write)('artisan');
    ($this->write)('.env', 'DB_DATABASE=shop');
    ($this->write)('storage/app/x', 'x');
    ($this->write)('public/uploads/photo.jpg', 'photo');
    $this->site->update(['repository' => 'shop/app']);
    GitHook::factory()->create(['site_id' => $this->site->id]);

    $backup = ($this->backup)(['paths' => ['public/uploads']]);

    expect($backup['contents'])->toContain('PART=.env')->toContain('PART=storage')->toContain('PART=public/uploads')
        ->and(file_get_contents("{$backup['dir']}/files/public/uploads/photo.jpg"))->toBe('photo');
});

test('archives of earlier versions are restored as before', function (): void {
    gnuTools();
    ($this->write)('index.php', 'new');
    $backup = ($this->backup)(['mode' => Modes::SITE]);
    // What an archive of 0.4 holds: no FILESET, no MODE.
    $old = "{$this->root}/old";
    File::copyDirectory($backup['dir'], $old);
    file_put_contents("{$old}/contents", "FILES=1\nBYTES=3\n");
    File::deleteDirectory("{$old}/extra");
    File::deleteDirectory("{$old}/docker");
    exec('tar -C '.escapeshellarg($old).' -czf '.escapeshellarg("{$this->root}/store/{$backup['run']->path}").' manifest.json contents database files');

    ($this->write)('index.php', 'changed');
    ($this->write)('added.php');
    ($this->restore)($backup['run'], 'files');

    expect(file_get_contents("{$this->siteDir}/index.php"))->toBe('new')->and(file_exists("{$this->siteDir}/added.php"))->toBeFalse();
});

test('the mode and the listed paths are set over the api and on the page, absolute paths by administrators only', function (): void {
    Sanctum::actingAs($this->user, ['read', 'write']);
    $base = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/site-backups";
    $this->user->update(['is_admin' => false]);

    $this->putJson("{$base}/sites/{$this->site->id}", ['storage' => $this->storage->id, 'mode' => 'laravel', 'paths' => ['storage/app/private']])
        ->assertOk()->assertJsonPath('plan.mode', 'laravel')->assertJsonPath('plan.paths', ['storage/app/private']);
    $this->putJson("{$base}/sites/{$this->site->id}", ['paths' => ['/etc/shadow']])->assertStatus(422)->assertJsonValidationErrors('paths');
    $this->putJson("{$base}/sites/{$this->site->id}", ['paths' => ['../other.example']])->assertStatus(422);
    $this->putJson("{$base}/sites/{$this->site->id}", ['mode' => 'custom', 'paths' => [], 'databases' => []])->assertStatus(422);
    $this->putJson("{$base}/sites/{$this->site->id}", ['mode' => 'everything'])->assertStatus(422);

    $this->user->update(['is_admin' => true]);
    $this->putJson("{$base}/sites/{$this->site->id}", ['paths' => ['/etc/nginx/conf.d/extra.conf']])->assertOk()->assertJsonPath('plan.paths', ['/etc/nginx/conf.d/extra.conf'])->assertJsonPath('plan.mode', 'laravel');

    // What an administrator listed stays when somebody else changes the plan.
    $this->user->update(['is_admin' => false]);
    $this->putJson("{$base}/sites/{$this->site->id}", ['mode' => 'auto', 'paths' => ['/etc/nginx/conf.d/extra.conf', 'storage']])->assertOk()->assertJsonPath('plan.mode', 'auto');

    expect(fn () => $this->manager->plan($this->site, ['mode' => 'custom', 'paths' => ['/srv/data']]))->toThrow(ValidationException::class);
});

test('the kind of site and what is listed are chosen on the page', function (): void {
    $this->actingAs($this->user);
    $this->manager->plan($this->site, ['storage' => $this->storage->id]);
    $this->get('/site-backups')->assertOk()->assertSee('What is backed up: Automatic');

    $this->post("/site-backups/sites/{$this->site->id}/plan", ['mode' => 'docker', 'paths' => "data\r\nlogs/app.log\n", 'databases' => ''])->assertRedirect();
    expect(SitePlan::query()->first())->mode->toBe('docker')->paths->toBe(['data', 'logs/app.log'])->databases->toBeNull();
    $this->get('/site-backups')->assertOk()->assertSee('What is backed up: Docker + 2 listed');

    // What makes no sense comes back as the reason, and nothing is changed.
    $this->post("/site-backups/sites/{$this->site->id}/plan", ['mode' => 'custom', 'paths' => '', 'databases' => ''])->assertRedirect()->assertSessionHas('site-backups.status', 'List at least one file, folder or database to back up.');
    expect(SitePlan::query()->first()->mode)->toBe('docker');
});
