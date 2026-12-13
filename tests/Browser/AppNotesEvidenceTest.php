<?php

use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\ThreadNote;
use Illuminate\Support\Facades\Storage;
use Pest\Browser\Support\Screenshot;

require_once __DIR__ . '/../Support/AppNotesFixtures.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';
require_once __DIR__ . '/../Support/LiveLayerHelpers.php';

/*
 * Screenshots of notes on the running app, in both themes, for the person who watches. Run with
 *   APP_NOTES_EVIDENCE=1 EVIDENCE_DIR=/path/to/folder vendor/bin/pest tests/Browser/AppNotesEvidenceTest.php
 * (the two-people shot needs the Reverb bundle and is skipped on the normal build).
 */

beforeEach(function () {
    if (getenv('APP_NOTES_EVIDENCE') !== '1' || ! getenv('EVIDENCE_DIR')) {
        test()->markTestSkipped('Set APP_NOTES_EVIDENCE=1 and EVIDENCE_DIR to record the evidence screenshots.');
    }
});

const EVIDENCE_APP_FRAME = '[data-testid="output-frame"]';
const EVIDENCE_APP_UNAVAILABLE = '[data-testid="app-notes-unavailable"]';

/** Opens the thread and its Preview tab in the theme. */
function evidenceAppPage(mixed $thread, mixed $person, string $theme): mixed
{
    test()->actingAs($person);
    $pending = visit(route('threads.show', $thread));

    return clickWhenReady(($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(1300, 900), '[data-testid="thread-dock-toggle-preview"]')
        ->wait(1.5);
}

/** Takes the screenshot and copies it to the evidence folder as `<state>-<theme>.png`. */
function appEvidenceShot(mixed $page, string $state, string $theme): void
{
    $name = "step-9-evidence-{$state}-{$theme}";
    $page->screenshot(filename: $name);

    if (! is_dir((string) getenv('EVIDENCE_DIR'))) {
        mkdir((string) getenv('EVIDENCE_DIR'), 0777, true);
    }

    copy(Screenshot::path($name), (string) getenv('EVIDENCE_DIR') . "/{$state}-{$theme}.png");
}

it('records the running app, note mode, the editor and the pinned note', function (string $theme) {
    [$thread, $priya] = appNotesPreviewWorld();
    $page = evidenceAppPage($thread, $priya, $theme);
    appEvidenceShot($page, 'app-target', $theme);

    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(EVIDENCE_APP_FRAME, fn ($frame) => $frame->hover('#marta'));
    $page->wait(0.4);
    appEvidenceShot($page, 'app-note-mode', $theme);

    $page->withinFrame(EVIDENCE_APP_FRAME, fn ($frame) => clickWhenReady($frame, '#marta'));
    $page->wait(0.5)->type('[data-testid="note-editor-body"]', 'Add the call date here.');
    appEvidenceShot($page, 'app-note-editor', $theme);

    $page->click('[data-testid="note-editor-save"]')->wait(1);
    $page->click('[data-testid="note-pin"]')->wait(0.3);
    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    runAppNoteScreenshot($thread, $note);
    $page = evidenceAppPage($thread, $priya, $theme);
    clickWhenReady($page, '[data-testid="note-pin"]')->wait(0.4);
    appEvidenceShot($page, 'app-note-pinned', $theme);

    $attachment = TaskAttachment::query()->findOrFail($note->refresh()->appAnchor()['screenshotAttachmentId']);
    if (! is_dir((string) getenv('EVIDENCE_DIR'))) {
        mkdir((string) getenv('EVIDENCE_DIR'), 0777, true);
    }
    file_put_contents((string) getenv('EVIDENCE_DIR') . "/app-note-screenshot-{$theme}.png", Storage::disk('artifacts')->get($attachment->disk_path));

    $page->click('[data-testid="notes-tray-send"]')->wait(1.5);
    $page->click('[data-testid="thread-dock-toggle-preview"]')->wait(0.5);
    appEvidenceShot($page, 'app-note-set-card', $theme);
})->with(['light', 'dark']);

it('records why notes are unavailable', function (string $theme) {
    [$thread, $priya] = appNotesPreviewWorld('strict');
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $page = evidenceAppPage($thread, $priya, $theme)->wait(5.5);
    appEvidenceShot($page, 'app-notes-unavailable-off', $theme);

    Repository::query()->where('slug', 'acme/widgets')->update(['preview_notes_policy_rewrite_enabled' => true]);
    $page = evidenceAppPage($thread, $priya, $theme)->wait(5.5);
    appEvidenceShot($page, 'app-notes-unavailable-on', $theme);
})->with(['light', 'dark']);

it('records the repository setting', function (string $theme) {
    [, $priya] = appNotesPreviewWorld();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'deployments_enabled' => true]);
    test()->actingAs($priya);
    $pending = visit(route('repos.settings.show', ['repository' => $repository, 'section' => 'previews']));
    $page = ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(1300, 900)->wait(1);
    appEvidenceShot($page, 'repository-previews-setting', $theme);
})->with(['light', 'dark']);

it('records a teammate on the running app', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$thread, $priya, $jonas, , $url] = liveLayerWorld();
        enableAppPreview($thread);
        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);
        test()->actingAs($jonas);
        $jonasPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);
        test()->actingAs($priya);
        $priyaPage->withinFrame(EVIDENCE_APP_FRAME, fn ($frame) => $frame->hover('#marta'));
        $jonasPage->wait(0.8);
        appEvidenceShot($jonasPage, 'app-two-people', $theme);
    });
})->with(['light', 'dark']);
