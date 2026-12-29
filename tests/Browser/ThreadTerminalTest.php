<?php

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\User;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
    config()->set('yak.ssh.internal_token', 'secret-token');
    shellsReadyForNewThreads();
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

function openTerminalTab($page): void
{
    allowTerminalOrigin($page);
    clickWhenReady($page, '[data-testid="thread-dock-toggle-terminal"]');
}

function statusIs(string $state): string
{
    return "document.querySelector('[data-testid=\"terminal-status\"]')?.dataset.state === '{$state}'";
}

test('the terminal connects, draws what is typed, and connects again with a new token after a drop', function () {
    $page = visit(route('threads.show', terminalRunningThread()));
    installTerminalSocketStub($page);
    openTerminalTab($page);

    waitForTerminal($page, statusIs('connected'));
    expect($page->script('window.__ws.url'))->toContain('/terminal/ws?token=');

    $page->keys('.xterm-helper-textarea', ['l', 's']);
    waitForTerminal($page, "window.__ws.sent.join('') === 'ls'");
    waitForTerminal($page, "document.querySelector('.xterm-rows').textContent.includes('ls')");

    $page->script('window.__ws.close(1006)');
    waitForTerminal($page, statusIs('lost'));
    $page->click('[data-testid="terminal-reconnect"]');

    waitForTerminal($page, statusIs('connected'));
    expect($page->script('window.__ws.urls.length'))->toBe(2)
        ->and($page->script('window.__ws.urls[0] !== window.__ws.urls[1]'))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});
