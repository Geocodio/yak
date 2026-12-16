import type { Page, WebSocketRoute } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

/**
 * The bridge: the session endpoint answers with an address, and the socket behind it records what the page types.
 * The bridge itself is covered by the Go tests.
 */
async function bridge(yak: Yak, page: Page): Promise<{ typed: string[]; sockets: WebSocketRoute[] }> {
    const record = { typed: [] as string[], sockets: [] as WebSocketRoute[] };
    let tokens = 0;
    yak.answer('POST', '/threads/thread01/terminal-sessions', () => ({ json: { url: `wss://bridge.example.test/terminal/ws?token=token-${++tokens}` } }));
    await page.routeWebSocket(/terminal\/ws/, (socket) => {
        record.sockets.push(socket);
        socket.onMessage((message) => typeof message !== 'string' && record.typed.push(message.toString()));
        socket.send(Buffer.from('$ '));
    });

    return record;
}

const status = (page: Page) => page.getByTestId('terminal-status');

test.describe('on a desktop', () => {
    test('shows no key row, and no working strip while Claude is busy', async ({ yak, page }) => {
        await bridge(yak, page);
        await yak.open('thread/changes/terminal', (props) => {
            props.thread.runnerState = 'busy';
        });

        await page.getByTestId('thread-dock-toggle-terminal').click();

        await expect(status(page)).toHaveAttribute('data-state', 'connected');
        await expect(page.getByTestId('terminal-keyrow')).toHaveCount(0);
        await expect(page.getByTestId('claude-working-strip')).toHaveCount(0);
    });

    test('answers a refused session with the refused state and does not connect again', async ({ yak, page }) => {
        const record = await bridge(yak, page);
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');

        await record.sockets[0].close({ code: 4403 });

        await expect(status(page)).toHaveAttribute('data-state', 'denied');
        await expect(page.getByTestId('terminal-denied')).toBeVisible();
        await page.clock.fastForward(120_000);
        expect(yak.sentTo('POST', '/threads/thread01/terminal-sessions')).toHaveLength(1);
    });

    test('says whose turn is running instead of opening a shell, and asks again later', async ({ yak, page }) => {
        yak.answer('POST', '/threads/thread01/terminal-sessions', { status: 409, json: { error: 'person_turn', person: 'Dana' } });
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();

        await expect(page.getByTestId('terminal-person-turn')).toContainText("Dana's turn is running");
        await expect(page.getByTestId('terminal-person-turn')).toContainText("Yak is using Dana's GitHub account right now, so only Dana can open a shell. The terminal opens again when the turn ends.");
        await expect(status(page)).toHaveAttribute('data-state', 'person_turn');

        await page.clock.fastForward(6000);

        await expect.poll(() => yak.sentTo('POST', '/threads/thread01/terminal-sessions').length).toBeGreaterThan(1);
    });

    test('counts down before a teammate\'s turn pauses the open shell, then pauses it and ignores typing', async ({ yak, page }) => {
        const record = await bridge(yak, page);
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');

        const pageNow = await page.evaluate(() => Date.now());
        await yak.open('thread/changes/terminal', (props) => {
            props.shellLock = { person: 'Dana', state: 'warning', until: new Date(pageNow + 8000).toISOString() };
        });
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(page.getByTestId('terminal-shell-warning')).toContainText(/This shell pauses in [0-9] s/);
        await expect(page.getByTestId('terminal-shell-warning')).toContainText("Dana sent a message, and Yak will use Dana's GitHub account for that turn. Your shell picks up where it left off when the turn ends.");

        await yak.open('thread/changes/terminal', (props) => {
            props.shellLock = { person: 'Dana', state: 'paused', until: null };
        });
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(page.getByTestId('terminal-shell-paused')).toContainText("Paused while Dana's turn runs");
        await expect(page.getByTestId('terminal-shell-paused')).toContainText("Yak is using Dana's GitHub account right now. Your shell picks up where it left off when the turn ends.");

        const before = record.typed.length;
        await page.getByTestId('terminal-view').click();
        await page.keyboard.type('ls');
        expect(record.typed.length).toBe(before);
    });

    test('opens the first extra tab as the dev server when the preview has a port, and later ones as shells', async ({ yak, page }) => {
        await bridge(yak, page);
        await yak.open('thread/changes/terminal', (props) => {
            props.thread.preview.port = 3000;
        });
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');

        await page.getByTestId('terminal-tab-add').click();
        await page.getByTestId('terminal-tab-add').click();

        await expect(page.getByTestId('terminal-tab-2')).toContainText('dev server');
        await expect(page.getByTestId('terminal-tab-3')).toContainText('shell 3');
    });

    test('opens extra tabs as plain shells when the preview has no port', async ({ yak, page }) => {
        await bridge(yak, page);
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');

        await page.getByTestId('terminal-tab-add').click();

        await expect(page.getByTestId('terminal-tab-2')).toContainText('shell 2');
    });

    test('names a full share per person on the waiting screen', async ({ yak, page }) => {
        yak.answer('POST', '/threads/thread01/terminal-sessions', { status: 202, json: { state: 'waiting', limit: 'person_share' } });
        await yak.open('thread/changes/terminal');

        await page.getByTestId('thread-dock-toggle-terminal').click();

        await expect(status(page)).toHaveAttribute('data-state', 'waiting');
        await expect(page.getByTestId('terminal-limit')).toContainText('You have reached your limit of');
        await expect(page.getByTestId('terminal-waiting')).toContainText('Waiting for a free slot');
    });

    test('shows a restore as restoring, not as a wait for a slot, however long it takes', async ({ yak, page }) => {
        yak.answer('POST', '/threads/thread01/terminal-sessions', { status: 202, json: { state: 'waiting', limit: null, restoring: true } });
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(page.getByTestId('terminal-waiting')).toContainText('Restoring the sandbox');

        await page.clock.fastForward(130_000);
        await yak.waitForSent('POST', '/threads/thread01/terminal-sessions', 3);

        await expect(status(page)).toHaveAttribute('data-state', 'waiting');
        await expect(page.getByTestId('terminal-waiting')).toContainText('Restoring the sandbox');
        await expect(page.getByText('No sandbox slot became free')).toHaveCount(0);
    });

    test('reports that no slot became free when a wait without a restore runs past the cap', async ({ yak, page }) => {
        yak.answer('POST', '/threads/thread01/terminal-sessions', { status: 202, json: { state: 'waiting', limit: null, restoring: false } });
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'waiting');

        await page.clock.fastForward(130_000);

        await expect(page.getByText('No sandbox slot became free')).toBeVisible();
    });

    test('tells a device-owned thread to teleport, and shows the command only when the server sent one', async ({ yak, page }) => {
        await yak.open('thread/changes/terminal', (props) => {
            props.thread.ownerSide = 'device';
            props.teleport.command = '/yak:yak teleport';
        });
        await page.getByTestId('thread-dock-toggle-terminal').click();

        await expect(page.getByTestId('terminal-device')).toBeVisible();
        await expect(page.getByTestId('terminal-teleport-command')).toBeVisible();
    });

    test('leaves the command off for a teammate of a device-owned thread', async ({ yak, page }) => {
        await yak.open('thread/changes/terminal', (props) => {
            props.thread.ownerSide = 'device';
            props.teleport.command = '';
        });
        await page.getByTestId('thread-dock-toggle-terminal').click();

        await expect(page.getByTestId('terminal-device')).toBeVisible();
        await expect(page.getByTestId('terminal-teleport-command')).toHaveCount(0);
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('sends control codes and arrows from the key row', async ({ yak, page }) => {
        const record = await bridge(yak, page);
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-phone-tab-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');
        await expect(page.getByTestId('terminal-keyrow')).toBeVisible();

        await page.getByTestId('terminal-key-ctrl').click();
        await expect(page.getByTestId('terminal-key-ctrl')).toHaveAttribute('aria-pressed', 'true');
        await page.locator('.xterm-helper-textarea').press('c');

        await expect.poll(() => record.typed).toContain('\x03');
        await expect(page.getByTestId('terminal-key-ctrl')).toHaveAttribute('aria-pressed', 'false');
        await page.getByTestId('terminal-key-up').click();
        await expect.poll(() => record.typed).toContain('\x1b[A');
    });

    test('shows the working strip only while Claude is busy', async ({ yak, page }) => {
        await bridge(yak, page);
        await yak.open('thread/changes/terminal', (props) => {
            props.thread.runnerState = 'busy';
        });
        await page.getByTestId('thread-phone-tab-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');

        await expect(page.getByTestId('claude-working-strip')).toHaveCount(1);
        await expect(page.getByTestId('terminal-working')).toHaveCount(0);
    });

    test('shows no working strip while Claude is idle', async ({ yak, page }) => {
        await bridge(yak, page);
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-phone-tab-terminal').click();
        await expect(status(page)).toHaveAttribute('data-state', 'connected');

        await expect(page.getByTestId('claude-working-strip')).toHaveCount(0);
    });

    test('gives the Terminal and Files tabs each their own view', async ({ yak, page }) => {
        await bridge(yak, page);
        await yak.open('thread/changes/terminal');

        await page.getByTestId('thread-phone-tab-terminal').click();
        await expect(page.getByTestId('terminal-panel')).toBeVisible();
        await expect(page.getByTestId('phone-terminal-switch')).toHaveCount(0);
        await page.getByTestId('thread-phone-tab-files').click();
        await expect(page.getByTestId('files-panel')).toBeVisible();
        await page.getByTestId('thread-phone-tab-terminal').click();
        await expect(page.getByTestId('terminal-panel')).toBeVisible();
    });
});
