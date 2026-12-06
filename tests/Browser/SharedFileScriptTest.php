<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../Support/AppNotesFixtures.php';

const BLOCKED_NOTE_MODE_EVENTS = [
    'click', 'dblclick', 'contextmenu', 'auxclick',
    'pointerdown', 'pointerup', 'pointerover', 'pointerout', 'pointerenter', 'pointerleave', 'pointermove',
    'mousedown', 'mouseup', 'mouseover', 'mouseout', 'mouseenter', 'mouseleave', 'mousemove',
];

/**
 * A shared file made by a real collection from the deal board fixture. A small script right after the charset
 * collects every message the window receives into `window.__got`; it runs before the page's DOMContentLoaded, so
 * the frame script's first message is caught too. `$extraHead` is added after it.
 *
 * @return array{0: User, 1: Artifact}
 */
function scriptedSharedFile(string $extraHead = ''): array
{
    Storage::fake('artifacts');
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);

    $user = User::factory()->create();
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    $collector = '<script>window.__got = []; window.addEventListener("message", function (event) { window.__got.push(event.data); });</script>' . $extraHead;
    $html = str_replace('<meta charset="utf-8">', '<meta charset="utf-8">' . $collector, (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')));

    $sandboxes->queueExecResult(Process::result((string) strlen($html)));
    $sandboxes->queueExecResult(Process::result(base64_encode($html)));
    app(ThreadArtifacts::class)->collectShared($thread, ['board.html']);

    return [$user, Artifact::query()->shared()->sole()];
}

function frameScriptPage(): mixed
{
    [$user, $file] = scriptedSharedFile();
    test()->actingAs($user);

    return visit(route('shared-files.raw', ['publicId' => $file->public_id, 'notes' => 1]))->wait(0.5);
}

/** Runs JavaScript in the page and returns its JSON-encoded result decoded. */
function evaluateInFrame(mixed $page, string $expression): mixed
{
    return json_decode((string) $page->script("JSON.stringify({$expression})"), true);
}

function postToFrame(mixed $page, array $message): void
{
    $page->script('window.postMessage(' . json_encode($message) . ", '*'); true");
}

/** The yak.notes messages that arrived since the last clear, as a list. */
function frameMessages(mixed $page, ?string $type = null): array
{
    $all = evaluateInFrame($page, 'window.__got.filter(function (m) { return m && typeof m.type === "string" && m.type.indexOf("yak.notes.") === 0 && ["yak.notes.mode", "yak.notes.track", "yak.notes.scrollTo"].indexOf(m.type) === -1; })');

    return $type === null ? $all : array_values(array_filter($all, fn (array $message): bool => $message['type'] === $type));
}

function clearFrameMessages(mixed $page): void
{
    $page->script('window.__got.length = 0; true');
}

function countDealButtonEvents(mixed $page): void
{
    $page->script('window.__counts = {}; ' . json_encode(BLOCKED_NOTE_MODE_EVENTS) . '.forEach(function (type) { window.__counts[type] = 0; document.getElementById("add-deal").addEventListener(type, function () { window.__counts[type]++; }); }); true');
}

function scrollableHeight(mixed $page): int|float
{
    return evaluateInFrame($page, 'Math.max(0, document.documentElement.scrollHeight - window.innerHeight)');
}

function hoverDispatchedPointerMoves(mixed $page, int $count, int $everyMilliseconds): void
{
    $page->script("var target = document.getElementById('add-deal'); var index = 0; var timer = setInterval(function () { target.dispatchEvent(new PointerEvent('pointermove', { bubbles: true, cancelable: true, clientX: 20 + index, clientY: 20 })); if (++index >= {$count}) { clearInterval(timer); } }, {$everyMilliseconds}); true");
}

it('says ready once after the page loaded', function () {
    $page = frameScriptPage();

    expect(frameMessages($page, 'yak.notes.ready'))->toBe([['type' => 'yak.notes.ready', 'version' => 1]]);
});

it('in note mode the page\'s own handlers see none of the pointer and mouse events', function (string $type) {
    $page = frameScriptPage();
    countDealButtonEvents($page);
    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    $page->wait(0.2);

    $page->script("document.getElementById('add-deal').dispatchEvent(new Event('{$type}', { bubbles: true, cancelable: true })); true");

    expect(evaluateInFrame($page, "window.__counts['{$type}']"))->toBe(0);
})->with(BLOCKED_NOTE_MODE_EVENTS);

it('in note mode a real click reaches no handler and an input does not take focus', function () {
    $page = frameScriptPage();
    countDealButtonEvents($page);
    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    $page->wait(0.2);

    $page->click('#add-deal')->click('#search')->wait(0.2);

    expect(evaluateInFrame($page, 'window.__counts'))->each->toBe(0)
        ->and(evaluateInFrame($page, 'document.getElementById("count").textContent'))->toBe('0')
        ->and(evaluateInFrame($page, 'document.activeElement && document.activeElement.id'))->not->toBe('search');
});

it('outside note mode the page\'s own handlers run', function () {
    $page = frameScriptPage();
    countDealButtonEvents($page);

    $page->click('#add-deal')->wait(0.2);

    expect(evaluateInFrame($page, 'window.__counts.click'))->toBe(1)
        ->and(evaluateInFrame($page, 'window.__counts.mousedown'))->toBe(1)
        ->and(evaluateInFrame($page, 'document.getElementById("count").textContent'))->toBe('1');

    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    $page->wait(0.2);
    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => false]);
    $page->wait(0.2)->click('#add-deal')->wait(0.2);

    expect(evaluateInFrame($page, 'window.__counts.click'))->toBe(2);
});

it('a pick names the element with a selector that finds it and its text without script or style', function () {
    $page = frameScriptPage();
    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    $page->wait(0.2);
    clearFrameMessages($page);

    $page->script("document.querySelector('.cards').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })); true");
    $pick = frameMessages($page, 'yak.notes.pick')[0];

    expect($pick['anchor']['tag'])->toBe('div')
        ->and($pick['anchor']['id'])->toMatch('/^y[a-z0-9]+$/')
        ->and($pick['anchor']['text'])->toStartWith('Northwind FreightRenewal in March')
        ->and($pick['anchor']['text'])->not->toContain('cardsReady')->not->toContain('color: #123')
        ->and(mb_strlen($pick['anchor']['text']))->toBeLessThanOrEqual(80)
        ->and($pick['rect']['width'])->toBeGreaterThan(0)
        ->and(evaluateInFrame($page, 'document.querySelector(' . json_encode($pick['anchor']['selector']) . ') === document.querySelector(".cards")'))->toBeTrue();
});

it('a click on body gives the selector body', function () {
    $page = frameScriptPage();
    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    $page->wait(0.2);
    clearFrameMessages($page);

    $page->script("document.body.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })); true");
    $pick = frameMessages($page, 'yak.notes.pick')[0];

    expect($pick['anchor']['selector'])->toBe('body')->and($pick['anchor']['tag'])->toBe('body');
});

it('reports a rect for a tracked anchor, and null after the element is removed', function () {
    $page = frameScriptPage();
    clearFrameMessages($page);

    postToFrame($page, ['type' => 'yak.notes.track', 'anchors' => [['key' => 'deal', 'anchor' => ['id' => null, 'selector' => '#add-deal', 'tag' => 'button', 'text' => 'Add deal']]]]);
    $page->wait(0.3);
    $first = array_last(frameMessages($page, 'yak.notes.rects'));

    expect($first['items'][0]['key'])->toBe('deal')->and($first['items'][0]['rect']['width'])->toBeGreaterThan(0);

    clearFrameMessages($page);
    $page->script("document.getElementById('add-deal').remove(); true");
    $page->wait(0.5);
    $after = array_last(frameMessages($page, 'yak.notes.rects'));

    expect($after['items'])->toBe([['key' => 'deal', 'rect' => null]]);
});

it('finds an anchor by its text when its id is gone', function () {
    $page = frameScriptPage();
    clearFrameMessages($page);

    postToFrame($page, ['type' => 'yak.notes.track', 'anchors' => [['key' => 'card', 'anchor' => ['id' => 'ygone', 'selector' => '#nope', 'tag' => 'h3', 'text' => 'Meridian Clinics']]]]);
    $page->wait(0.3);
    $rect = array_last(frameMessages($page, 'yak.notes.rects'))['items'][0]['rect'];
    $expected = evaluateInFrame($page, '(function () { var h = [].find.call(document.querySelectorAll("h3"), function (e) { return e.textContent === "Meridian Clinics"; }); var b = h.getBoundingClientRect(); return { x: b.left + scrollX, y: b.top + scrollY }; })()');

    expect($rect['x'])->toEqual($expected['x'])->and($rect['y'])->toEqual($expected['y']);
});

it('a nested scroller moves the rects but sends no scroll', function () {
    $page = frameScriptPage();
    postToFrame($page, ['type' => 'yak.notes.track', 'anchors' => [['key' => 'row', 'anchor' => ['id' => null, 'selector' => '.scroller > li:first-child', 'tag' => 'li', 'text' => 'Row 1']]]]);
    $page->wait(0.3);
    $before = array_last(frameMessages($page, 'yak.notes.rects'))['items'][0]['rect']['y'];
    clearFrameMessages($page);

    $page->script("document.querySelector('.scroller').scrollTop = 40; true");
    $page->wait(0.5);
    $after = array_last(frameMessages($page, 'yak.notes.rects'))['items'][0]['rect']['y'];

    expect($after)->toBeLessThan($before)->and(frameMessages($page, 'yak.notes.scroll'))->toBe([]);
});

it('keeps reporting while the tab is hidden', function () {
    $page = frameScriptPage();
    $page->script("document.body.style.height = '3000px'; true");
    postToFrame($page, ['type' => 'yak.notes.track', 'anchors' => [['key' => 'deal', 'anchor' => ['id' => null, 'selector' => '#add-deal', 'tag' => 'button', 'text' => 'Add deal']]]]);
    $page->wait(0.3);
    $page->script("Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }); Object.defineProperty(document, 'hidden', { configurable: true, get: () => true }); document.dispatchEvent(new Event('visibilitychange')); true");
    clearFrameMessages($page);

    $page->script('window.scrollTo(0, 80); true');
    $page->wait(0.5);

    expect(frameMessages($page, 'yak.notes.rects'))->not->toBe([])
        ->and(array_last(frameMessages($page, 'yak.notes.rects'))['items'][0]['rect']['width'])->toBeGreaterThan(0)
        ->and(array_last(frameMessages($page, 'yak.notes.scroll')))->toBe(['type' => 'yak.notes.scroll', 'x' => 0, 'y' => 80, 'maxY' => scrollableHeight($page)]);
});

it('scrollTo moves the document and only the document\'s own scroll is sent', function () {
    $page = frameScriptPage();
    $page->script("document.body.style.height = '3000px'; true");
    clearFrameMessages($page);

    postToFrame($page, ['type' => 'yak.notes.scrollTo', 'x' => 0, 'y' => 120]);
    $page->wait(0.4);

    expect(evaluateInFrame($page, 'window.scrollY'))->toBe(120)
        ->and(array_last(frameMessages($page, 'yak.notes.scroll')))->toBe(['type' => 'yak.notes.scroll', 'x' => 0, 'y' => 120, 'maxY' => scrollableHeight($page)]);
});

it('sends N and Escape, but not N typed into an input', function () {
    $page = frameScriptPage();
    clearFrameMessages($page);

    $page->script("document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'n', bubbles: true })); true");
    $page->script("document.getElementById('search').dispatchEvent(new KeyboardEvent('keydown', { key: 'n', bubbles: true })); true");
    $page->script("document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'n', ctrlKey: true, bubbles: true })); true");
    $page->script("document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); true");
    $page->wait(0.2);

    expect(frameMessages($page, 'yak.notes.key'))->toBe([['type' => 'yak.notes.key', 'key' => 'n']]);

    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    $page->wait(0.2);
    clearFrameMessages($page);
    $page->script("document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); true");
    $page->wait(0.2);

    expect(frameMessages($page, 'yak.notes.key'))->toBe([['type' => 'yak.notes.key', 'key' => 'Escape']]);
});

it('cannot read the parent page or Yak\'s cookies', function () {
    $probe = '<script>setTimeout(function () { var result = {}; try { void window.parent.document.title; result.parent = "read"; } catch (error) { result.parent = error.name; } try { void document.cookie; result.cookie = "read"; } catch (error) { result.cookie = error.name; } window.parent.postMessage({ probe: result }, "*"); }, 1200);</script>';
    [$user, $file] = scriptedSharedFile($probe);
    $this->actingAs($user);

    $page = visit(route('shared-files.show', ['publicId' => $file->public_id]));
    $page->script('window.__probe = null; window.addEventListener("message", function (event) { if (event.data && event.data.probe) { window.__probe = event.data.probe; } }); true');
    $page->wait(2.5);

    expect(evaluateInFrame($page, 'window.__probe'))->toBe(['parent' => 'SecurityError', 'cookie' => 'SecurityError'])
        ->and(evaluateInFrame($page, '(function () { try { void frames[0].document.cookie; return "read"; } catch (error) { return error.name; } })()'))->toBe('SecurityError')
        ->and(evaluateInFrame($page, 'document.querySelector("iframe").getAttribute("sandbox")'))->toBe('allow-scripts');
});

it('reports the pointer only after the page asks for it', function () {
    $page = frameScriptPage();
    $page->hover('#search')->hover('#add-deal')->wait(0.3);

    expect(frameMessages($page, 'yak.notes.pointer'))->toBe([]);

    postToFrame($page, ['type' => 'yak.notes.share', 'pointer' => true]);
    $page->wait(0.2)->hover('#search')->hover('#add-deal')->wait(0.3);

    $pointer = array_last(frameMessages($page, 'yak.notes.pointer'));

    expect($pointer['anchor']['tag'])->toBe('button')
        ->and($pointer['anchor']['text'])->toBe('Add deal')
        ->and($pointer['mode'])->toBe('point')
        ->and($pointer['x'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(1)
        ->and($pointer['y'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(1);

    postToFrame($page, ['type' => 'yak.notes.share', 'pointer' => false]);
    $page->wait(0.2);
    clearFrameMessages($page);
    $page->hover('#search')->hover('#add-deal')->wait(0.3);

    expect(frameMessages($page, 'yak.notes.pointer'))->toBe([]);
});

it('reports the pointer in note mode while the page gets no pointer events', function () {
    $page = frameScriptPage();
    countDealButtonEvents($page);
    postToFrame($page, ['type' => 'yak.notes.mode', 'on' => true]);
    postToFrame($page, ['type' => 'yak.notes.share', 'pointer' => true]);
    $page->wait(0.2)->hover('#search')->hover('#add-deal')->wait(0.3);

    $pointer = array_last(frameMessages($page, 'yak.notes.pointer'));

    expect($pointer['mode'])->toBe('note')
        ->and($pointer['anchor']['text'])->toBe('Add deal')
        ->and(evaluateInFrame($page, 'window.__counts.pointermove'))->toBe(0);
});

it('reports at most about 15 pointer messages a second', function () {
    $page = frameScriptPage();
    postToFrame($page, ['type' => 'yak.notes.share', 'pointer' => true]);
    $page->wait(0.2);
    clearFrameMessages($page);

    hoverDispatchedPointerMoves($page, 40, 25);
    $page->wait(1.6);

    $count = count(frameMessages($page, 'yak.notes.pointer'));

    expect($count)->toBeGreaterThan(5)->toBeLessThanOrEqual(16);
});

it('sends the scrollable height after ready and on scroll', function () {
    $page = frameScriptPage();

    $first = frameMessages($page, 'yak.notes.scroll')[0] ?? null;

    expect($first)->not->toBeNull()
        ->and($first['maxY'])->toBe(scrollableHeight($page));

    $page->script("document.body.style.height = '3000px'; true");
    clearFrameMessages($page);
    $page->script('window.scrollTo(0, 80); true');
    $page->wait(0.4);

    $last = array_last(frameMessages($page, 'yak.notes.scroll'));

    expect($last['y'])->toBe(80)
        ->and($last['maxY'])->toBe(scrollableHeight($page))
        ->and($last['maxY'])->toBeGreaterThan(1000);
});

it('reports the page when it starts, after pushState and after back, and nothing for a hash change', function () {
    registerAppNotesFixtureRoutes();
    test()->actingAs(User::factory()->create());

    $page = visit('/test/app-notes/app')->wait(0.5);

    expect(frameMessages($page, 'yak.notes.location'))->toBe([['type' => 'yak.notes.location', 'path' => '/test/app-notes/app']]);

    $page->click('#open-northwind')->wait(0.2);

    expect(array_last(frameMessages($page, 'yak.notes.location')))->toBe(['type' => 'yak.notes.location', 'path' => '/contacts/northwind?tab=calls']);

    $page->click('#go-back')->wait(0.3);

    expect(array_last(frameMessages($page, 'yak.notes.location')))->toBe(['type' => 'yak.notes.location', 'path' => '/test/app-notes/app']);

    clearFrameMessages($page);
    $page->script("location.hash = '#section'; true");
    $page->wait(0.2);

    expect(frameMessages($page, 'yak.notes.location'))->toBe([]);
});

it('posts only to the origin named in data-yak-parent', function () {
    registerAppNotesFixtureRoutes();
    test()->actingAs(User::factory()->create());

    $page = visit('/test/app-notes/app?parent=' . urlencode('https://dashboard.example.test'))->wait(0.5);
    $page->click('#open-northwind')->wait(0.2);

    expect(frameMessages($page))->toBe([]);
});

it('keeps posting to any origin when the tag names no parent, as a shared file does', function () {
    $page = frameScriptPage();

    expect(frameMessages($page, 'yak.notes.ready'))->toHaveCount(1);
});
