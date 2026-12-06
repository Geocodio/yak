<?php

use App\Models\Repository;
use App\Models\ThreadNote;

require_once __DIR__ . '/../Support/AppNotesFixtures.php';

const APP_FRAME = '[data-testid="output-frame"]';
const APP_UNAVAILABLE = '[data-testid="app-notes-unavailable"]';

/** Opens the thread and its Preview tab, which frames the running app. */
function appNotesPage(mixed $thread, mixed $person, string $theme = 'light'): mixed
{
    test()->actingAs($person);
    $pending = visit(route('threads.show', $thread));

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(1300, 900)
        ->click('[data-testid="thread-dock-toggle-preview"]')
        ->wait(1.5);
}

/** Turns note mode on and pins a note on the call entry of the app fixture. */
function pinAppNote(mixed $page, string $body = 'Add the call date here.'): mixed
{
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(APP_FRAME, fn ($frame) => $frame->click('#marta'));

    return $page->wait(0.5)
        ->type('[data-testid="note-editor-body"]', $body)
        ->click('[data-testid="note-editor-save"]')
        ->wait(1);
}

it('pins a note on the running app', function () {
    [$thread, $priya] = appNotesPreviewWorld();

    $page = appNotesPage($thread, $priya);
    $page->assertPresent('[data-testid="output-stage"]')->assertMissing('[data-testid="preview-frame"]');
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(APP_FRAME, fn ($frame) => $frame->click('#marta'));
    $page->wait(0.5)->assertSeeIn('[data-testid="note-editor"]', 'New note · “Call with Marta Visser”');
    $page->type('[data-testid="note-editor-body"]', 'Add the call date here.')->click('[data-testid="note-editor-save"]')->wait(1);

    $page->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->assertSeeIn('[data-testid="notes-tray"]', '1 note for Claude')
        ->assertSeeIn('[data-testid="notes-tray"]', 'on the running app')
        ->assertNoJavaScriptErrors();

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->surface->value)->toBe('app')
        ->and($note->anchor['path'])->toBe('/')
        ->and($note->anchor['text'])->toBe('Call with Marta Visser')
        ->and($note->anchor['frameWidth'])->toBeGreaterThan(300)
        ->and($note->anchor['rect']['width'])->toBeGreaterThan(0);
});

it('shows pins only on their page', function () {
    [$thread, $priya] = appNotesPreviewWorld();

    $page = appNotesPage($thread, $priya);
    pinAppNote($page);
    $page->assertPresent('[data-testid="note-pin"]');

    $page->withinFrame(APP_FRAME, fn ($frame) => $frame->click('#open-northwind'));
    $page->wait(0.6)->assertMissing('[data-testid="note-pin"]');

    $page->withinFrame(APP_FRAME, fn ($frame) => $frame->click('#go-back'));
    $page->wait(0.6)->assertPresent('[data-testid="note-pin"][data-note-number="1"]');
});

it('says why notes are unavailable and names the repository setting', function () {
    [$thread, $priya] = appNotesPreviewWorld('strict');
    Repository::factory()->create(['slug' => 'acme/widgets']);

    $page = appNotesPage($thread, $priya);
    $page->assertMissing(APP_UNAVAILABLE);
    expect($page->script('document.querySelector(\'[data-testid="note-mode-toggle"]\').disabled'))->toBeTrue();
    $page->wait(5.5)->assertPresent(APP_UNAVAILABLE)
        ->assertAttribute(APP_UNAVAILABLE, 'data-reason', 'not_ready')
        ->assertSeeIn(APP_UNAVAILABLE, "Notes are not available on this app. Yak's notes script did not start in it, most likely because the app's content security policy allows scripts only by nonce. Turn on “Allow notes on apps with a nonce-only policy” in the repository's Previews settings.")
        ->assertAttribute('[data-testid="app-notes-settings-link"]', 'href', '/repos/acme/widgets/settings/previews')
        ->assertNoJavaScriptErrors();
});

it('says only that the script did not start when the repository already allows the rewrite', function () {
    [$thread, $priya] = appNotesPreviewWorld('strict');
    Repository::factory()->create(['slug' => 'acme/widgets', 'preview_notes_policy_rewrite_enabled' => true]);

    $page = appNotesPage($thread, $priya);
    $page->wait(5.5)->assertAttribute(APP_UNAVAILABLE, 'data-reason', 'not_ready')
        ->assertSeeIn(APP_UNAVAILABLE, "Notes are not available on this app. Yak's notes script did not start in it.")
        ->assertMissing('[data-testid="app-notes-settings-link"]');
});

it('recovers when the script starts late', function () {
    [$thread, $priya] = appNotesPreviewWorld('strict', 7);

    $page = appNotesPage($thread, $priya);
    $page->wait(5.5)->assertPresent(APP_UNAVAILABLE);
    $page->wait(3)->assertMissing(APP_UNAVAILABLE);
    $page->click('[data-testid="note-mode-toggle"]')->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'true');
});

it('ignores a nested frame and a page on another origin inside the frame', function () {
    [$thread, $priya] = appNotesPreviewWorld();

    $page = appNotesPage($thread, $priya);
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);

    $forged = '{ type: "yak.notes.pick", anchor: { id: null, selector: "body", tag: "body", text: "forged" }, rect: { x: 0, y: 0, width: 10, height: 10 } }';
    $page->withinFrame(APP_FRAME, fn ($frame) => $frame->script('var nested = document.createElement("iframe"); nested.srcdoc = "<script>top.postMessage(' . str_replace('"', '\"', $forged) . ', \"*\")<\/script>"; document.body.appendChild(nested); true'));
    $page->wait(0.6)->assertMissing('[data-testid="note-editor"]');

    $page->withinFrame(APP_FRAME, fn ($frame) => $frame->script('location.href = "http://127.0.0.1:" + ' . json_encode((string) request()->getPort()) . ' + "/test/app-notes-forge"; true'));
    $page->wait(1)->assertMissing('[data-testid="note-editor"]')->assertNoJavaScriptErrors();
});

it('shows the plain preview frame when the install setting is off', function () {
    [$thread, $priya] = appNotesPreviewWorld();
    config(['yak.threads.app_notes' => false]);

    $page = appNotesPage($thread, $priya);
    $page->assertPresent('[data-testid="preview-frame"]')
        ->assertMissing('[data-testid="output-stage"]')
        ->assertMissing('[data-testid="note-mode-toggle"]')
        ->assertMissing(APP_UNAVAILABLE)
        ->assertNoJavaScriptErrors();
});
