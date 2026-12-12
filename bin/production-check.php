<?php

// Run inside a VitoDeploy checkout whose routes and configuration are cached, as on a production instance:
// php artisan tinker --execute 'require "app/Vito/Plugins/Wrklst/VitoBackupPolicies/bin/production-check.php";'
//
// Routes a plugin adds are not part of Vito's route cache. This makes sure they still answer, and that Vito's own
// pages are not disturbed by the plugin.

use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Plugin;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (! app()->routesAreCached() || ! app()->configurationIsCached()) {
    throw new RuntimeException('Routes and configuration have to be cached for this check.');
}

(new Plugin)->boot();
(new Plugin)->boot(); // Starting twice must not fail either: Vito switches a plugin off whose start throws.

$page = app(Kernel::class)->handle(Request::create('/login'));

if ($page->getStatusCode() !== 200) {
    throw new RuntimeException('The sign-in page answered '.$page->getStatusCode().'.');
}

$request = Request::create('/api/projects/1/servers/1/backup-policies');
$request->headers->set('Accept', 'application/json');
$api = app(Kernel::class)->handle($request);

// Without a token the endpoint has to be there and refuse, not be missing.
if ($api->getStatusCode() !== 401) {
    throw new RuntimeException('The endpoint answered '.$api->getStatusCode().' without a token, expected 401.');
}

echo 'production-ok';
