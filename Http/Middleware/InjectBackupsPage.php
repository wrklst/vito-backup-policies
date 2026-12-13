<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Middleware;

use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Http\Controllers\SiteBackupPageController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Adds the plugin's script to every full page Vito sends, so that Vito's Backups pages show the backups the plugin
 * takes. Vito's interface is a compiled React application without a hook for plugins, so the script is placed
 * from here; Inertia's in-app navigations keep it, which is why it also goes on the sign-in page.
 *
 * Nothing in here may ever cost Vito its own page: any doubt about the response and any error leave it untouched.
 */
final class InjectBackupsPage
{
    public const string MARKER = 'data-site-backups';

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        try {
            if (! $request->isMethod('GET')
                || $request->headers->has('X-Inertia')
                || $request->is(SiteBackupPageController::PATH, SiteBackupPageController::PATH.'/*')
                || ! $response instanceof Response
                || ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
                return $response;
            }

            $html = $response->getContent();

            if (! is_string($html) || str_contains($html, self::MARKER) || ($position = stripos($html, '</head>')) === false) {
                return $response;
            }

            $tag = '<script src="'.e(SiteBackupPageController::asset('backups.js')).'" '.self::MARKER
                .' data-page="'.e(url('/'.SiteBackupPageController::PATH)).'" defer></script>';

            // Laravel keeps what a response was made from and forgets it when the content is replaced. Vito's own
            // tests and other middleware read it, so it is put back.
            $original = $response->original;
            $response->setContent(substr_replace($html, $tag, $position, 0));
            $response->original = $original;
            $response->headers->remove('Content-Length');
        } catch (Throwable $exception) {
            report($exception);
        }

        return $response;
    }
}
