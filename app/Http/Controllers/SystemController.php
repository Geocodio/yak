<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The System section: cboxdk/laravel-telemetry-ui's own pages inside Yak's
 * layout. `/system/{path}` mirrors the package's paths (`p/queues`,
 * `explore/traces`, `traces/{id}` ...), so every link the package builds
 * lands on a Yak URL. The panels fetch their data from the package's API
 * under `telemetryBase`, which the `viewTelemetryUi` gate protects. The
 * servers page of Yak stands in for the package's system and host pages.
 */
class SystemController extends Controller
{
    /** Package paths that lead to the servers page, as `/system` itself does. */
    private const SERVERS_PATHS = ['p/system', 'p/hosts', 'p/servers'];

    /**
     * A section the package serves, then exactly one id. The page hands the
     * id to the package, which builds API request paths from it, so slashes,
     * dot segments and query characters are refused here rather than
     * steering the viewer's browser to another endpoint.
     */
    private const PATH_PATTERN = '#^(p|explore|entities|entity|traces|errors)/(?!\.\.?$)[A-Za-z0-9_.:-]+$#';

    public function __invoke(?string $path = null): Response|RedirectResponse
    {
        if ($path === null || in_array($path, self::SERVERS_PATHS, true)) {
            return redirect()->route('servers.index');
        }

        abort_unless(preg_match(self::PATH_PATTERN, $path) === 1, 404);

        return Inertia::render('System/Index', [
            'telemetryBase' => '/' . trim((string) config('telemetry-ui.path'), '/'),
            'path' => $path,
        ]);
    }
}
