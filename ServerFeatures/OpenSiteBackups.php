<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\ServerFeatures;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\SiteBackupPageController;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpenSiteBackups extends Action
{
    public function name(): string
    {
        return 'Open';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        // Built without looking anything up: Vito asks every action for its form whenever servers are listed.
        return DynamicForm::make([
            DynamicField::make('about')->alert()->options(['type' => 'info'])
                ->description('Backups of whole sites, files and databases in one archive, with restore. Opens the page of all sites.'),
        ]);
    }

    public function handle(Request $request): void
    {
        throw new HttpResponseException(Inertia::location(url('/'.SiteBackupPageController::PATH)));
    }
}
