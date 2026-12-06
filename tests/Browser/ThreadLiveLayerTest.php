<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';

const LIVE_CHIP = '[data-testid="live-join-chip"]';

/**
 * A team thread with one shared board.html collected through the product's entry point, and the two people who work in it.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: Artifact, 4: string}
 */
function liveLayerWorld(): array
{
    [$thread, $priya, $jonas, $file] = sharedPreviewWorld();

    return [$thread, $priya, $jonas, $file, "/threads/{$thread->public_id}"];
}

/** Opens Preview on the shared file through the picker, as a person does. */
function openLiveFile(mixed $page, Artifact $file): mixed
{
    return openSharedPreviewFile($page, $file);
}

it('shows the chip with who is in which output and opens it on Join them', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5);

        $jonasPage->assertPresent(LIVE_CHIP)
            ->assertSeeIn(LIVE_CHIP, 'Priya is in board.html')
            ->assertMissing('[data-testid="shared-file-view"]')
            ->screenshot(filename: "step-8-join-chip-{$theme}");

        $jonasPage->click('[data-testid="live-join-chip-button"]')->wait(1.5);

        $jonasPage->assertPresent('[data-testid="shared-file-view"]')
            ->assertMissing(LIVE_CHIP)
            ->assertNoJavaScriptErrors();
    });
})->with(['light', 'dark']);

it('tells a person who joins later where the others are', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        openLiveFile($priyaPage, $file);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        $jonasPage->wait(1.5);

        $jonasPage->assertPresent(LIVE_CHIP)->assertSeeIn(LIVE_CHIP, 'Priya is in board.html');
    });
});

it('hides the chip when the teammate closes Preview', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5)->assertPresent(LIVE_CHIP);

        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]');
        $jonasPage->wait(1.5)->assertMissing(LIVE_CHIP);
    });
});

it('shows no chip to a person who has the same output open', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        test()->actingAs($jonas);
        openLiveFile($jonasPage, $file);
        $priyaPage->wait(1.5);

        $priyaPage->assertMissing(LIVE_CHIP);
        $jonasPage->assertMissing(LIVE_CHIP);
    });
});
