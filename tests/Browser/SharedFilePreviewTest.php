<?php

use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

const SHARED_PREVIEW_FRAME = '[data-testid="output-frame"]';
const SHARED_PREVIEW_CARD = '.cards article:nth-of-type(2) h3';

/**
 * Priya's team thread with one finished turn and one shared HTML file (the deal board fixture) collected through the
 * product's own entry point. The file is tall, so there is something to scroll.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: Artifact}
 */
function sharedPreviewWorld(): array
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);

    [$thread, $priya, $jonas] = recapWorld();
    // Typing in the composer and opening Files tell the sandbox's idle timer.
    app(ThreadSandbox::class)->shouldReceive('touch', 'markSessionOpen')->byDefault();
    Storage::fake('artifacts');
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    $file = collectSharedHtml($thread, sharedPreviewHtml(), 'board.html', $run);

    return [$thread->refresh(), $priya, $jonas, $file];
}

function sharedPreviewHtml(string $extraBody = ''): string
{
    return str_replace('</body>', $extraBody . '<div style="height: 3000px"></div></body>', (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')));
}

function sharedPreviewPage(Thread $thread, User $user, string $theme = 'light', int $width = 1300): mixed
{
    test()->actingAs($user);
    $pending = visit(route('threads.show', $thread));

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 900);
}

/** Opens Preview and picks the shared file in the picker. */
function openSharedPreviewFile(mixed $page, Artifact $file): mixed
{
    return $page->click('[data-testid="thread-dock-toggle-preview"]')
        ->click('[data-testid="preview-target-picker"]')
        ->click("[data-testid=\"preview-target-file:{$file->public_id}\"]")
        ->wait(1.5);
}

/** Turns note mode on and pins a note on the Meridian Clinics card of the file. */
function pinSharedPreviewNote(mixed $page, string $body = 'Make this card wider.'): mixed
{
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click(SHARED_PREVIEW_CARD));

    return $page->wait(0.5)
        ->type('[data-testid="note-editor-body"]', $body)
        ->click('[data-testid="note-editor-save"]')
        ->wait(1);
}

/** The pin's distance from the top of the window, as the page measures it. */
function sharedPreviewPinTop(mixed $page): float
{
    return (float) $page->script("document.querySelector('[data-testid=\"note-pin\"]').getBoundingClientRect().top");
}

function sharedPreviewFrameScroll(mixed $page): float
{
    $scroll = 0.0;
    $page->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use (&$scroll): void {
        $scroll = (float) $frame->script('window.scrollY');
    });

    return $scroll;
}

it('pins a note on an element and shows its pin where the element is', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    pinSharedPreviewNote($page);

    $page->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'false')
        ->assertNoJavaScriptErrors();

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->body)->toBe('Make this card wider.')->and($note->anchor['text'])->toBe('Meridian Clinics');
});

it('keeps the pin on its element while the file scrolls', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    pinSharedPreviewNote($page);
    $before = sharedPreviewPinTop($page);

    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->script('window.scrollTo(0, 60); true'));
    $page->wait(0.6);

    expect(round($before - sharedPreviewPinTop($page)))->toBe(60.0);
});

it('ignores a pick the file sends while note mode is off', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $forged = '{ type: "yak.notes.pick", anchor: { id: null, selector: "body", tag: "body", text: "Forged" }, rect: { x: 10, y: 10, width: 50, height: 20 } }';
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->script("parent.postMessage({$forged}, '*'); true"));

    $page->wait(0.5)->assertMissing('[data-testid="note-editor"]')->assertNoJavaScriptErrors();
});

it('ignores a malformed or oversized message from the file', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    pinSharedPreviewNote($page);
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);

    $messages = [
        '{ type: "yak.notes.pick", anchor: { id: null, selector: "x".repeat(2000), tag: "div", text: "t" }, rect: { x: 1, y: 1, width: 1, height: 1 } }',
        '{ type: "yak.notes.pick", anchor: { id: null, selector: "body", tag: "div", text: "t" }, rect: { x: NaN, y: 1, width: 1, height: 1 } }',
        '{ type: "yak.notes.rects", items: Array.from({ length: 501 }, (_, index) => ({ key: "k" + index, rect: null })) }',
        '"yak.notes.pick"',
        '{ type: "yak.notes.unknown" }',
    ];
    $page->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use ($messages): void {
        foreach ($messages as $message) {
            $frame->script("parent.postMessage({$message}, '*'); true");
        }
    });

    $page->wait(0.5)
        ->assertMissing('[data-testid="note-editor"]')
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->assertNoJavaScriptErrors();
});

it('keeps a draft open while a new version arrives, then shows the new version at the same scroll', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click(SHARED_PREVIEW_CARD));
    $page->wait(0.5)->type('[data-testid="note-editor-body"]', 'Make it wider.');
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->script('window.scrollTo(0, 600); true'));
    $page->wait(0.5);

    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'));
    // The page notices the new version on its own: the show key carries a shared-files fingerprint.
    $page->wait(9);

    $page->assertPresent('[data-testid="note-editor"]')
        ->assertValue('[data-testid="note-editor-body"]', 'Make it wider.')
        ->assertAttributeContains(SHARED_PREVIEW_FRAME, 'src', 'version=1');

    $page->click('[data-testid="note-editor-save"]')->wait(2.5);

    $page->assertAttributeContains(SHARED_PREVIEW_FRAME, 'src', 'version=2')->assertNoJavaScriptErrors();
    expect(sharedPreviewFrameScroll($page))->toBe(600.0)
        ->and(ThreadNote::query()->where('thread_id', $thread->id)->sole()->anchor['version'])->toBe(1);
});

it('marks a done note with a check, a brief tint and a quiet dot that says from note 1', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    pinSharedPreviewNote($page);
    $page->script('window.__tints = 0; new MutationObserver((records) => { records.forEach((record) => record.addedNodes.forEach((node) => { if (node.nodeType === 1 && node.matches(\'[data-testid="note-just-done"]\')) { window.__tints++; } })); }).observe(document.body, { childList: true, subtree: true }); true');

    $page->click('[data-testid="notes-tray-send"]')->wait(1);
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread, $run);
    $page->wait(8)->assertAttribute('[data-testid="note-pin"]', 'data-note-state', 'sent');

    expect(reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Widened it.'])->isError)->toBeFalse();
    pushRecapLine($thread, resultEvent('Done.'));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    test()->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();

    $page->wait(8)
        ->assertAttribute('[data-testid="note-pin"]', 'data-note-state', 'done')
        ->assertAttribute('[data-testid="note-mark"]', 'title', 'from note 1')
        ->assertNoJavaScriptErrors();
    expect((int) $page->script('window.__tints'))->toBeGreaterThan(0);
});

it('lists the running app and each shared HTML file in the picker, with the version', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'));

    $page = sharedPreviewPage($thread, $priya)->click('[data-testid="thread-dock-toggle-preview"]')->click('[data-testid="preview-target-picker"]');

    $page->assertPresent('[data-testid="preview-target-menu"]')
        ->assertSeeIn('[data-testid="preview-target-menu"]', 'Running app')
        ->assertSeeIn('[data-testid="preview-target-menu"]', 'Shared files')
        ->assertSeeIn('[data-testid="preview-target-app"]', 'Branch preview')
        ->assertSeeIn("[data-testid=\"preview-target-file:{$file->public_id}\"]", 'board.html')
        ->assertSeeIn("[data-testid=\"preview-target-file:{$file->public_id}\"]", 'Version 2')
        ->assertNoJavaScriptErrors();
});

it('opens the shared file in the dock with the version pill and the idle hint', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);

    $page->assertSeeIn('[data-testid="shared-file-version-pill"]', 'Shared file')
        ->assertDontSeeIn('[data-testid="shared-file-version-pill"]', 'Version')
        ->assertSeeIn('[data-testid="notes-hint"]', 'Turn on Add note or press N, then click anything to leave a note for Claude')
        ->assertAttribute('[data-testid="notes-hint"]', 'data-hint', 'idle')
        ->assertAttribute('[data-testid="note-mode-toggle"]', 'title', 'Add note (N)')
        ->assertAttribute(SHARED_PREVIEW_FRAME, 'sandbox', 'allow-scripts')
        ->assertAttributeContains(SHARED_PREVIEW_FRAME, 'src', 'notes=1')
        ->assertNoJavaScriptErrors();
});

it('turns note mode on with N and off with Escape, but not while typing in the composer', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->type('[data-testid="thread-composer-input"]', 'n');
    $page->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'false');

    $page->script('document.activeElement.blur(); true');
    $page->keys('[data-testid="shared-file-bar"]', 'n')->wait(0.3);
    $page->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'true')
        ->assertAttribute('[data-testid="notes-hint"]', 'data-hint', 'mode')
        ->assertSeeIn('[data-testid="notes-hint"]', 'Click anything to pin a note. Esc cancels.');

    $page->keys('[data-testid="shared-file-bar"]', 'Escape')->wait(0.3);
    $page->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'false');
});

it('turns note mode off with Escape typed inside the frame', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->click('[data-testid="note-mode-toggle"]')->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'true');
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); true"));

    $page->wait(0.5)->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'false');
});

it('compares Before and After', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'));

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->assertSeeIn('[data-testid="shared-file-version-pill"]', 'Version 2')
        ->assertAttributeContains(SHARED_PREVIEW_FRAME, 'src', 'version=2');
    pinSharedPreviewNote($page);

    $page->click('[data-testid="shared-file-before"]')->wait(1)
        ->assertAttributeContains(SHARED_PREVIEW_FRAME, 'src', 'version=1')
        ->assertMissing('[data-testid="note-pin"]')
        ->assertAttribute('[data-testid="note-mode-toggle"]', 'disabled', '');
    $page->click('[data-testid="shared-file-after"]')->wait(1)
        ->assertAttributeContains(SHARED_PREVIEW_FRAME, 'src', 'version=2')
        ->assertPresent('[data-testid="note-pin"]');
});

it('says why Before is not available for a file saved before Yak kept versions', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'));
    Artifact::query()->whereKey($file->id)->update(['kept_from_version' => null]);

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->assertAttribute('[data-testid="shared-file-before"]', 'disabled', '')->hover('[data-testid="shared-file-before-wrap"]')->wait(1);

    $page->assertSee('Yak did not keep the version before this one, so there is nothing to compare.');
});

it('shows the Preview tab exactly as before in a thread without a shared HTML file', function () {
    [$thread, $priya] = sharedPreviewWorld();
    Artifact::query()->delete();

    $page = sharedPreviewPage($thread->refresh(), $priya)->click('[data-testid="thread-dock-toggle-preview"]')->wait(1.5);

    $page->assertPresent('[data-testid="preview-toolbar"]')
        ->assertMissing('[data-testid="preview-target-picker"]')
        ->assertMissing('[data-testid="note-mode-toggle"]')
        ->assertMissing('[data-testid="notes-hint"]')
        ->assertMissing('[data-testid="shared-file-view"]')
        ->assertScript("performance.getEntriesByType('resource').filter((entry) => entry.name.includes('/raw')).length", 0)
        ->assertNoJavaScriptErrors();
});

it('alone, the bar shows no asked by and pins carry no colour or name', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    pinSharedPreviewNote($page);

    $page->assertPresent('[data-testid="note-pin"]')
        ->assertMissing('[data-testid="note-pin"][data-person-colour]')
        ->assertMissing('[data-testid="shared-file-bar"] [data-testid="person-chip"]')
        ->assertMissing('[data-testid="shared-file-bar"] [data-person-colour]')
        ->click('[data-testid="note-pin"]')
        ->assertDontSeeIn('[data-testid="note-pin-bubble"]', 'Priya');

    expect($thread->participants()->count())->toBe(1);
});

it('with a teammate, the bar names who asked for the version and pins carry the author\'s colour', function () {
    [$thread, $priya, $jonas, $file] = sharedPreviewWorld();
    $run = recapAsk($thread, $jonas, 'Add a footer to the board.');
    startRecapTurn($thread, $run);
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'), 'board.html', $run);
    postNote($thread, $jonas, sharedFileNotePayload($file->refresh(), ['body' => 'Make this card wider.', 'anchor' => ['selector' => '.cards article:nth-of-type(2) h3', 'tag' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();

    $page = openSharedPreviewFile(sharedPreviewPage($thread->refresh(), $priya), $file);

    $page->assertPresent('[data-testid="note-pin"][data-note-number="1"][data-person-colour]')
        ->assertSeeIn('[data-testid="shared-file-bar"] [data-testid="person-chip"]', 'asked by Jonas')
        ->click('[data-testid="note-pin"]')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Jonas');
});

it('opens a shared file card\'s Open in the Preview tab, and Open in a new tab still opens the viewer', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = sharedPreviewPage($thread, $priya);
    $page->assertAttribute('[data-testid="thread-shared-files"] [data-testid="shared-file-open-tab"]', 'href', route('shared-files.show', ['publicId' => $file->public_id]))
        ->assertAttribute('[data-testid="thread-shared-files"] [data-testid="shared-file-open-tab"]', 'target', '_blank')
        ->click('[data-testid="thread-shared-files"] [data-testid="shared-file-open"]')
        ->wait(1.5);

    $page->assertVisible('[data-testid="preview-panel"]')
        ->assertPresent('[data-testid="shared-file-view"]')
        ->assertSeeIn('[data-testid="preview-target-picker"]', 'board.html')
        ->assertNoJavaScriptErrors();
});

it('opens the file from the Overview rail in Preview', function () {
    [$thread, $priya] = sharedPreviewWorld();

    $page = sharedPreviewPage($thread, $priya);
    $page->click('[data-testid="rail-shared-file"] [data-testid="shared-file-open"]')->wait(1.5);

    $page->assertVisible('[data-testid="preview-panel"]')->assertPresent('[data-testid="shared-file-view"]')->assertNoJavaScriptErrors();
});

it('links the shared HTML file in Files to its rendered view', function () {
    [$thread, $priya] = sharedPreviewWorld();
    $sandboxes = app(SandboxManager::class);
    $bytes = sharedPreviewHtml();
    $sandboxes->queueExecResult(Process::result("f\t" . strlen($bytes) . "\t.yak-artifacts/shared/board.html\0"));
    foreach ([1, 2] as $_) {
        $sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));
    }

    $page = sharedPreviewPage($thread, $priya, 'light', 1600)->click('[data-testid="thread-dock-toggle-files"]')->click('[data-testid="files-tree-item"]')->wait(1);
    $page->assertPresent('[data-testid="files-view-open-preview"]')
        ->click('[data-testid="files-view-open-preview"]')
        ->wait(1.5);

    $page->assertPresent('[data-testid="shared-file-view"]')->assertNoJavaScriptErrors();
});

it('jumps from a note set\'s Show pin to the pin on the shared file', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p class="deep" style="margin-top: 1500px">Deep element</p>'));

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click('.deep'));
    $page->wait(0.5)->type('[data-testid="note-editor-body"]', 'Say more here.')->click('[data-testid="note-editor-save"]')->wait(1);
    $page->click('[data-testid="notes-tray-send"]')->wait(1.5);
    $page->click('[data-testid="thread-dock-toggle-preview"]')->wait(0.5)->assertMissing('[data-testid="preview-panel"]');

    $page->hover('[data-testid="note-set-card"]')->click('[data-testid="note-set-show-pin"]')->wait(2);

    $page->assertPresent('[data-testid="shared-file-view"]')->assertPresent('[data-testid="note-pin-bubble"]')->assertSeeIn('[data-testid="note-pin-bubble"]', 'Say more here.');
    expect(sharedPreviewFrameScroll($page))->toBeGreaterThan(1000.0);
});

it('keeps opening a new tab from the card in the phone\'s web view', function () {
    [$thread, $priya] = sharedPreviewWorld();
    [, $headers] = phoneWithHeaders(['user_id' => $priya->id]);

    visitEmbedThread($thread, $headers, 390, 800)
        ->assertPresent('[data-testid="shared-file-open"]')
        ->assertAttribute('[data-testid="shared-file-open"]', 'target', '_blank')
        ->assertMissing('[data-testid="shared-file-open-tab"]')
        ->assertNoJavaScriptErrors();
});

function sharedPreviewShot(mixed $page, string $state, string $theme): void
{
    $page->wait(1.5)->assertNoJavaScriptErrors()->screenshot(fullPage: false, filename: "step7-{$state}-{$theme}");
}

function skipUnlessSharedFileEvidence(): void
{
    if (! env('SHARED_FILE_EVIDENCE')) {
        test()->markTestSkipped('Set SHARED_FILE_EVIDENCE=1 to record the shared file screenshots.');
    }
}

it('records the shared file note flow for the evidence folder', function (string $theme) {
    skipUnlessSharedFileEvidence();
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = sharedPreviewPage($thread, $priya, $theme);
    sharedPreviewShot($page, 'card-open-buttons', $theme);

    $page->click('[data-testid="thread-shared-files"] [data-testid="shared-file-open"]')->wait(1.5);
    sharedPreviewShot($page, 'file-in-preview', $theme);

    $page->click('[data-testid="preview-target-picker"]');
    sharedPreviewShot($page, 'target-menu', $theme);
    $page->click('[data-testid="preview-target-picker"]')->wait(0.3);

    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->hover(SHARED_PREVIEW_CARD));
    sharedPreviewShot($page, 'note-mode-hover', $theme);

    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click(SHARED_PREVIEW_CARD));
    $page->wait(0.5)->type('[data-testid="note-editor-body"]', 'Make this card wider.');
    sharedPreviewShot($page, 'note-draft', $theme);

    $page->click('[data-testid="note-editor-save"]')->wait(1);
    sharedPreviewShot($page, 'pins-and-tray', $theme);

    $page->click('[data-testid="notes-tray-send"]')->wait(1);
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread, $run);
    expect(reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Widened it.'])->isError)->toBeFalse();
    pushRecapLine($thread, resultEvent('Done.'));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    test()->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();
    $page->wait(8)->assertAttribute('[data-testid="note-pin"]', 'data-note-state', 'done');
    sharedPreviewShot($page, 'done-mark', $theme);
})->with(['light', 'dark']);

it('records the before and after states for the evidence folder', function (string $theme) {
    skipUnlessSharedFileEvidence();
    [$thread, $priya, , $file] = sharedPreviewWorld();
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'));

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya, $theme), $file);
    $page->click('[data-testid="shared-file-before"]')->wait(1);
    sharedPreviewShot($page, 'before-after', $theme);

    Artifact::query()->whereKey($file->id)->update(['kept_from_version' => null]);
    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya, $theme), $file);
    $page->hover('[data-testid="shared-file-before-wrap"]')->wait(1);
    sharedPreviewShot($page, 'before-unavailable', $theme);
})->with(['light', 'dark']);

it('records the files link and the teammate states for the evidence folder', function (string $theme) {
    skipUnlessSharedFileEvidence();
    [$thread, $priya, $jonas, $file] = sharedPreviewWorld();
    $sandboxes = app(SandboxManager::class);
    $bytes = sharedPreviewHtml();
    $sandboxes->queueExecResult(Process::result("f\t" . strlen($bytes) . "\t.yak-artifacts/shared/board.html\0"));
    foreach ([1, 2] as $_) {
        $sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));
    }
    $page = sharedPreviewPage($thread, $priya, $theme, 1600)->click('[data-testid="thread-dock-toggle-files"]')->click('[data-testid="files-tree-item"]')->wait(1);
    sharedPreviewShot($page, 'files-open-in-preview', $theme);

    $run = recapAsk($thread, $jonas, 'Add a footer to the board.');
    startRecapTurn($thread, $run);
    collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'), 'board.html', $run);
    postNote($thread, $jonas, sharedFileNotePayload($file->refresh(), ['body' => 'Make this card wider.', 'anchor' => ['selector' => '.cards article:nth-of-type(2) h3', 'tag' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();
    $page = openSharedPreviewFile(sharedPreviewPage($thread->refresh(), $priya, $theme), $file);
    $page->click('[data-testid="note-pin"]');
    sharedPreviewShot($page, 'with-teammate', $theme);
})->with(['light', 'dark']);

it('records the app target for the evidence folder', function (string $theme) {
    skipUnlessSharedFileEvidence();
    [$thread, $priya] = sharedPreviewWorld();
    Artifact::query()->delete();

    $page = sharedPreviewPage($thread->refresh(), $priya, $theme)->click('[data-testid="thread-dock-toggle-preview"]')->wait(1.5);
    sharedPreviewShot($page, 'app-target-unchanged', $theme);
})->with(['light', 'dark']);

it('runs the file\'s own script and styles in the dock and in the viewer, with its line breaks as written', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $rendered = fn (mixed $frame): array => [
        (int) $frame->script("document.querySelectorAll('li.followup').length"),
        (string) $frame->script("document.querySelector('li.followup:last-child') ? document.querySelector('li.followup:last-child').textContent : ''"),
        (int) $frame->script("document.querySelectorAll('.followup-note br').length"),
        (string) $frame->script("getComputedStyle(document.querySelector('.columns > .column')).paddingTop"),
    ];

    $inDock = [];
    $page->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use (&$inDock, $rendered): void {
        $inDock = $rendered($frame);
    });

    test()->actingAs($priya);
    $viewer = visit(route('shared-files.show', ['publicId' => $file->public_id]))->wait(1);
    $inViewer = [];
    $viewer->withinFrame('iframe', function ($frame) use (&$inViewer, $rendered): void {
        $inViewer = $rendered($frame);
    });

    expect($inDock)->toBe([3, 'Follow-up 3', 1, '4px'])
        ->and($inViewer)->toBe([3, 'Follow-up 3', 1, '4px']);
});

it('stores the place the page sends for a picked element, so Claude reads a path that exists in its own file', function () {
    [$thread, $priya, , $file] = sharedPreviewWorld();

    $page = openSharedPreviewFile(sharedPreviewPage($thread, $priya), $file);
    $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click('#search'));
    $page->wait(0.5)
        ->type('[data-testid="note-editor-body"]', 'Make this field wider.')
        ->click('[data-testid="note-editor-save"]')
        ->wait(1)
        ->assertNoJavaScriptErrors();

    $anchor = ThreadNote::query()->where('thread_id', $thread->id)->sole()->anchor;
    $keptId = null;
    preg_match('/<input[^>]*id="search"[^>]*data-yak-id="([^"]+)"/', (string) Storage::disk('artifacts')->get($file->versionPath(1)), $match);
    $keptId = $match[1] ?? null;

    expect($keptId)->not->toBeNull()
        ->and($anchor['yakId'])->toBe($keptId)
        ->and($anchor['selector'])->toBe('[data-yak-id="' . $keptId . '"]')
        ->and($anchor['tag'])->toBe('input')
        ->and($anchor['elementPath'])->toBe('body > div:nth-of-type(1) > input:nth-of-type(1)')
        ->and($anchor['claudeYakId'])->toBeNull();
});
