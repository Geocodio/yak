<?php

use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Models\Device;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
    config()->set('yak.ssh.internal_token', 'secret-token');
});

/**
 * A running sandbox keeps the session endpoint off Incus: the browser server boots its own app container without the test fakes.
 */
function terminalRunningThread(): Thread
{
    return Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_state_changed_at' => now()]);
}

/**
 * Replaces WebSocket with a recording fake that echoes every input frame. The bridge itself is covered by the Go tests;
 * the session endpoint behind it is the real route.
 */
function installTerminalSocketStub($page): void
{
    // The page must have loaded before the stub goes in, or a later navigation replaces it.
    $page->assertPresent('[data-testid="thread-header"]');
    $page->script(<<<'JS'
(() => {
    const record = (window.__ws = { sent: [], control: [], urls: [], url: null, sockets: [], push: null, close: null });
    const decoder = new TextDecoder();
    class FakeSocket {
        static OPEN = 1;
        constructor(url) {
            this.url = url;
            this.readyState = 0;
            this.binaryType = 'blob';
            record.url = url;
            record.urls.push(url);
            record.sockets.push(this);
            setTimeout(() => {
                this.readyState = 1;
                this.onopen && this.onopen({});
                // A real shell prints its welcome splash straight away; the overlay lifts on these first bytes.
                setTimeout(() => this.onmessage && this.onmessage({ data: new TextEncoder().encode('$ ').buffer }), 0);
            }, 0);
        }
        send(data) {
            if (typeof data === 'string') {
                record.control.push(data);

                return;
            }
            record.sent.push(decoder.decode(data));
            const echo = new Uint8Array(data).slice().buffer;
            setTimeout(() => this.onmessage && this.onmessage({ data: echo }), 0);
        }
        close(code = 1000) {
            if (this.readyState === 3) {
                return;
            }
            this.readyState = 3;
            this.onclose && this.onclose({ code });
        }
    }
    const latest = () => record.sockets[record.sockets.length - 1];
    record.push = (text) => latest().onmessage({ data: new TextEncoder().encode(text).buffer });
    record.close = (code) => latest().close(code);
    const RealWebSocket = window.WebSocket;
    // Only the terminal socket is faked; the page's realtime socket keeps using the real class.
    window.WebSocket = new Proxy(RealWebSocket, {
        construct: (target, args) => (String(args[0]).includes('/terminal/ws') ? new FakeSocket(...args) : new target(...args)),
    });
    // Keep the automatic reconnect from racing the assertions; the Reconnect button is the path under test.
    window.__yakTerminalBackoff = [600000];
})();
JS);
}

function allowTerminalOrigin($page): void
{
    $parts = parse_url($page->url());
    config()->set('yak.ssh.terminal_allowed_origins', [$parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')]);
}

function waitForTerminal($page, string $condition): void
{
    $found = $page->script(<<<JS
new Promise((resolve) => {
    const started = performance.now();
    const tick = () => (({$condition}) ? resolve(true) : performance.now() - started > 8000 ? resolve(false) : setTimeout(tick, 50));
    tick();
})
JS);

    expect($found)->toBeTrue("Timed out waiting for: {$condition}");
}

function openTerminalTab($page, bool $isPhone = false): void
{
    allowTerminalOrigin($page);
    $page->click($isPhone ? '[data-testid="thread-phone-tab-terminal"]' : '[data-testid="thread-dock-toggle-terminal"]');
}

function statusIs(string $state): string
{
    return "document.querySelector('[data-testid=\"terminal-status\"]')?.dataset.state === '{$state}'";
}

test('the terminal connects with the token from the session endpoint', function () {
    $thread = terminalRunningThread();
    $page = visit(route('threads.show', $thread));
    installTerminalSocketStub($page);

    openTerminalTab($page);

    waitForTerminal($page, statusIs('connected'));
    $page->assertSeeIn('[data-testid="terminal-status"]', 'Connected');
    expect($page->script('window.__ws.url'))->toContain('/terminal/ws?token=')
        ->and($page->script('document.querySelector(\'[data-testid="terminal-footer"]\')'))->toBeNull()
        ->and($page->script('document.querySelector(\'[data-testid="terminal-panel"]\').textContent'))->not->toContain('Closing a tab ends its shell.');
    $page->assertNoJavaScriptErrors();
});

test('typed input reaches the bridge and its echo is drawn', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->keys('.xterm-helper-textarea', ['l', 's']);

    waitForTerminal($page, "window.__ws.sent.join('') === 'ls'");
    waitForTerminal($page, "document.querySelector('.xterm-rows').textContent.includes('ls')");
    $page->assertNoJavaScriptErrors();
});

test('a dropped connection shows lost state and reconnects with a new token', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->script('window.__ws.close(1006)');
    waitForTerminal($page, statusIs('lost'));
    $page->assertSeeIn('[data-testid="terminal-status"]', 'Disconnected');
    $page->assertSeeIn('[data-testid="terminal-lost"]', 'The terminal lost its connection');
    $page->assertSeeIn('[data-testid="terminal-lost"]', 'Reconnect to open a new shell. Anything you typed while disconnected was not sent.');
    $page->assertPresent('.xterm');
    expect($page->script('document.querySelector(\'[data-testid="terminal-lost"]\').classList.contains("absolute")'))->toBeFalse();

    $page->click('[data-testid="terminal-reconnect"]');

    waitForTerminal($page, statusIs('connected'));
    expect($page->script('window.__ws.urls.length'))->toBe(2)
        ->and($page->script('window.__ws.urls[0] !== window.__ws.urls[1]'))->toBeTrue();
});

test('a 4403 close shows the refused state and does not reconnect', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    $page->script('window.__yakTerminalBackoff = [50]');
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->script('window.__ws.close(4403)');

    waitForTerminal($page, statusIs('denied'));
    $page->assertPresent('[data-testid="terminal-denied"]')->wait(0.5);
    expect($page->script('window.__ws.urls.length'))->toBe(1);
});

test('the phone key row sends control codes and arrows', function () {
    $page = visit(route('threads.show', terminalRunningThread()))->on()->mobile()->assertPresent('[data-testid="thread-header"]');
    installTerminalSocketStub($page);
    openTerminalTab($page, true);
    waitForTerminal($page, statusIs('connected'));

    $page->assertPresent('[data-testid="terminal-keyrow"]');
    $page->click('[data-testid="terminal-key-ctrl"]');
    expect($page->script('document.querySelector(\'[data-testid="terminal-key-ctrl"]\').getAttribute("aria-pressed")'))->toBe('true');

    $page->keys('.xterm-helper-textarea', ['c']);
    waitForTerminal($page, "window.__ws.sent.includes('\\x03')");
    expect($page->script('document.querySelector(\'[data-testid="terminal-key-ctrl"]\').getAttribute("aria-pressed")'))->toBe('false');

    $page->click('[data-testid="terminal-key-up"]');
    waitForTerminal($page, "window.__ws.sent.includes('\\x1b[A')");
    $page->assertNoJavaScriptErrors();
});

test('the key row is absent at desktop width', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->assertMissing('[data-testid="terminal-keyrow"]');
});

test('the phone shows the working strip only while Claude is busy', function () {
    $thread = terminalRunningThread();
    $thread->update(['runner_state' => RunnerState::Busy]);
    $page = visit(route('threads.show', $thread))->on()->mobile()->assertPresent('[data-testid="thread-header"]');
    installTerminalSocketStub($page);
    openTerminalTab($page, true);
    waitForTerminal($page, statusIs('connected'));

    expect($page->script('document.querySelectorAll(\'[data-testid="claude-working-strip"]\').length'))->toBe(1);
    $page->assertMissing('[data-testid="terminal-working"]');
});

test('the phone Terminal and Files tabs each show their own view', function () {
    $page = visit(route('threads.show', terminalRunningThread()))->on()->mobile()->assertPresent('[data-testid="thread-header"]');
    openTerminalTab($page, true);

    $page->assertPresent('[data-testid="terminal-panel"]')
        ->assertMissing('[data-testid="phone-terminal-switch"]')
        ->click('[data-testid="thread-phone-tab-files"]')
        ->assertPresent('[data-testid="files-panel"]')
        ->click('[data-testid="thread-phone-tab-terminal"]')
        ->assertPresent('[data-testid="terminal-panel"]')
        ->assertNoJavaScriptErrors();
});

test('the working strip is absent at desktop width', function () {
    $thread = terminalRunningThread();
    $thread->update(['runner_state' => RunnerState::Busy]);
    $page = visit(route('threads.show', $thread));
    installTerminalSocketStub($page);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->assertMissing('[data-testid="claude-working-strip"]');
});

test('the first extra tab is the dev server when the preview has a port, later ones are shells', function () {
    $thread = terminalRunningThread();
    Cache::put("thread-preview:manifest:{$thread->id}", ['port' => 3000, 'coldStart' => null], 3600);
    $page = visit(route('threads.show', $thread));
    installTerminalSocketStub($page);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->click('[data-testid="terminal-tab-add"]')->click('[data-testid="terminal-tab-add"]');

    $page->assertSeeIn('[data-testid="terminal-tab-2"]', 'dev server')->assertSeeIn('[data-testid="terminal-tab-3"]', 'shell 3');
});

test('extra tabs are plain shells when the preview has no port', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('connected'));

    $page->click('[data-testid="terminal-tab-add"]');

    $page->assertSeeIn('[data-testid="terminal-tab-2"]', 'shell 2');
});

test('a device-owned thread shows the teleport command only to its owner', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $ownThread = Thread::factory()->ownedByDevice(Device::factory()->create(['user_id' => $user->id])->id)->create();
    $page = visit(route('threads.show', $ownThread));
    openTerminalTab($page);
    waitUntilPresent($page, '[data-testid="terminal-device"]');
    $page->assertPresent('[data-testid="terminal-teleport-command"]');

    $page = visit(route('threads.show', Thread::factory()->ownedByDevice()->create()));
    openTerminalTab($page);
    waitUntilPresent($page, '[data-testid="terminal-device"]');
    $page->assertMissing('[data-testid="terminal-teleport-command"]');
});

test('a full per person share is named on the waiting screen', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    $page->script(<<<'JS'
(() => {
    const realFetch = window.fetch;
    window.fetch = (input, init) => String(input).includes('/terminal-sessions')
        ? Promise.resolve(new Response(JSON.stringify({ state: 'waiting', limit: 'person_share' }), { status: 202, headers: { 'Content-Type': 'application/json' } }))
        : realFetch(input, init);
})();
JS);
    openTerminalTab($page);
    waitForTerminal($page, statusIs('waiting'));

    $page->assertSeeIn('[data-testid="terminal-limit"]', 'You have reached your limit of');
    $page->assertSeeIn('[data-testid="terminal-waiting"]', 'waiting for a free slot');
    $page->assertNoJavaScriptErrors();
});

test('a restore is shown as restoring, not as a slot wait', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    $page->script(<<<'JS'
(() => {
    const realFetch = window.fetch;
    const realNow = Date.now;
    window.fetch = (input, init) => {
        if (!String(input).includes('/terminal-sessions')) {
            return realFetch(input, init);
        }
        window.__restoreCalls = (window.__restoreCalls ?? 0) + 1;
        if (window.__restoreCalls > 1) {
            Date.now = () => realNow() + 130000;
        }

        return Promise.resolve(new Response(JSON.stringify({ state: 'waiting', limit: null, restoring: true }), { status: 202, headers: { 'Content-Type': 'application/json' } }));
    };
})();
JS);
    openTerminalTab($page);
    waitForTerminal($page, 'window.__restoreCalls >= 3');

    $page->assertScript(statusIs('waiting'), true);
    $page->assertSeeIn('[data-testid="terminal-waiting"]', 'being restored');
    $page->assertDontSee('No sandbox slot became free');
    $page->assertNoJavaScriptErrors();
});

test('a wait past the cap without a restore reports no free slot', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    $page->script(<<<'JS'
(() => {
    const realFetch = window.fetch;
    const realNow = Date.now;
    window.fetch = (input, init) => {
        if (!String(input).includes('/terminal-sessions')) {
            return realFetch(input, init);
        }
        window.__waitCalls = (window.__waitCalls ?? 0) + 1;
        if (window.__waitCalls > 1) {
            Date.now = () => realNow() + 130000;
        }

        return Promise.resolve(new Response(JSON.stringify({ state: 'waiting', limit: null, restoring: false }), { status: 202, headers: { 'Content-Type': 'application/json' } }));
    };
})();
JS);
    openTerminalTab($page);
    waitForTerminal($page, "document.body.innerText.includes('No sandbox slot became free')");

    $page->assertSee('No sandbox slot became free');
    $page->assertNoJavaScriptErrors();
});
