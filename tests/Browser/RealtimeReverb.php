<?php

use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Broadcast;

/*
 * Browser tests of live updates and presence need a Reverb server the browser can reach, so the frontend bundle must be built with
 *   VITE_REVERB_APP_KEY=yak-e2e-key VITE_REVERB_HOST=127.0.0.1 VITE_REVERB_PORT=18080 npm run build
 */
const REALTIME_E2E_KEY = 'yak-e2e-key';
const REALTIME_E2E_PORT = 18080;

function startReverb(): mixed
{
    // A server that already listens belongs to another run: the page would use it, and lose its events when that run stops.
    for ($attempt = 0; $socket = @fsockopen('127.0.0.1', REALTIME_E2E_PORT); $attempt++) {
        fclose($socket);

        if ($attempt === 50) {
            stopThrowawayRedis();
            test()->fail('Another Reverb uses port ' . REALTIME_E2E_PORT . '. Run this again when it has stopped.');
        }

        usleep(100_000);
    }

    $process = proc_open(
        [PHP_BINARY, 'artisan', 'reverb:start', '--host=127.0.0.1', '--port=' . REALTIME_E2E_PORT],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        base_path(),
        array_merge(getenv(), [
            'REVERB_APP_ID' => 'yak-e2e',
            'REVERB_APP_KEY' => REALTIME_E2E_KEY,
            'REVERB_APP_SECRET' => 'yak-e2e-secret',
            'REVERB_HOST' => '127.0.0.1',
            'REVERB_PORT' => (string) REALTIME_E2E_PORT,
            'REVERB_SCHEME' => 'http',
        ]),
    );

    for ($attempt = 0; $attempt < 100; $attempt++) {
        if ($socket = @fsockopen('127.0.0.1', REALTIME_E2E_PORT)) {
            fclose($socket);

            return $process;
        }

        usleep(100_000);
    }

    proc_terminate($process);
    stopThrowawayRedis();
    test()->fail('Reverb did not start.');
}

/** A live test needs the bundle of `npm run build:test`. The workflow on GitHub builds it, so a missing one fails there. */
function needRealtimeBundle(): void
{
    $bundle = implode('', array_map('file_get_contents', glob(public_path('build/assets/*.js')) ?: []));

    if (! str_contains($bundle, REALTIME_E2E_KEY)) {
        $message = 'This bundle has no live connection. Run `npm run build:test` first.';
        getenv('CI') ? test()->fail($message) : test()->markTestSkipped($message);
    }
}

/**
 * Starts Reverb for the browser and points broadcasting at it. The caller stops the returned process.
 */
function useRealtimeReverb(): mixed
{
    $reverb = startReverb();

    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => REALTIME_E2E_KEY,
        'broadcasting.connections.reverb.secret' => 'yak-e2e-secret',
        'broadcasting.connections.reverb.app_id' => 'yak-e2e',
        'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => REALTIME_E2E_PORT, 'scheme' => 'http', 'useTLS' => false],
    ]);
    app()->forgetInstance(BroadcastManager::class);
    Broadcast::purge();
    require base_path('routes/channels.php');

    return $reverb;
}

/**
 * Signs in as the person (in the light or the dark theme), opens the thread page and waits until its presence subscription succeeded.
 * The browser runs the app in the test's own process, so the next call signs the next person in. A request of this page that is
 * still open then is answered as that person, and the page reloads as them, so this also waits until the page is quiet.
 *
 * @param  array<string, mixed>  $options  Playwright page options, such as `['reducedMotion' => 'reduce']`.
 */
function joinAs(User $user, string $url, string $theme = 'light', array $options = []): mixed
{
    test()->actingAs($user);
    $page = $theme === 'dark' ? visit($url, $options)->inDarkMode() : visit($url, $options);
    $threadId = basename(parse_url($url, PHP_URL_PATH));

    for ($attempt = 0; $attempt < 60; $attempt++) {
        $isSubscribed = $page->script("window.Echo?.connector?.channels?.['presence-thread-presence.{$threadId}']?.subscription?.subscribed === true");

        if ($isSubscribed === true) {
            waitUntilQuiet($page);

            return $page;
        }

        usleep(250_000);
    }

    test()->fail("The presence channel of {$threadId} was not joined.");
}
