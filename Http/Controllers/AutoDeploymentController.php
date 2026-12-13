<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers;

use App\Exceptions\SourceControlIsNotConnected;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Switch the auto deployment of a site (deploy on every push) on or off. Vito has the switch on the page of the
 * site and no endpoint for it; a tool that moves sites to Vito needs one.
 */
class AutoDeploymentController extends Controller
{
    public function update(Request $request, Project $project, Server $server, Site $site): JsonResponse
    {
        abort_unless($project->id === $server->project_id && $site->server_id === $server->id, 404, 'Site not found in server');
        $this->authorize('update', [$site, $server]);
        abort_if($site->sourceControl === null, 422, 'The site is not connected to a source control.');

        try {
            $request->boolean('enabled', true) ? $site->enableAutoDeployment() : $site->disableAutoDeployment();
        } catch (SourceControlIsNotConnected) {
            abort(422, 'The source control of the site cannot reach its repository.');
        }

        return response()->json(['site' => $site->id, 'domain' => $site->domain, 'auto_deploy' => $site->refresh()->isAutoDeployment()]);
    }
}
