import { mkdirSync } from 'node:fs';
import type { Page, WebSocketRoute } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { address, frame, openReview, tab, type Props } from './reviewHelpers.ts';

const sessions = `${address}/app/terminal-sessions`;
const status = (page: Page) => page.getByTestId('terminal-status').filter({ visible: true });
const screen = (page: Page) => page.getByTestId('terminal-view').filter({ visible: true });
const WELCOME = 'Your own copy of pull request #41, with this change.\r\nChanges in this copy are not saved to the pull request.\r\n\r\n';

/** The host: it gives an address and a socket that records what the page types. */
async function host(yak: Yak, page: Page): Promise<{ typed: string[]; sockets: WebSocketRoute[] }> {
    const record = { typed: [] as string[], sockets: [] as WebSocketRoute[] };
    yak.answer('POST', sessions, ({ body }) => ({ json: { url: `wss://bridge.example.test/terminal/ws?token=${body.side}`, token: 'token', expires_at: '2026-03-02T09:01:00Z' } }));
    await page.routeWebSocket(/terminal\/ws/, (socket) => {
        record.sockets.push(socket);
        socket.onMessage((message) => record.typed.push(message.toString()));
        socket.send(Buffer.from(`${socket.url().endsWith('base') ? WELCOME.replace('with this', 'before this') : WELCOME}sam@copy:/workspace$ `));
    });

    return record;
}

const connected = async (page: Page): Promise<void> => {
    await expect(status(page)).toHaveAttribute('data-state', 'connected');
    // The terminal reports its first size a moment after it opens, and that counts as use.
    await page.clock.runFor(500);
};
const nextPoll = (page: Page) => page.clock.runFor(21_000);
const refuse = (yak: Yak, error: string, code = 409) => yak.answer('POST', sessions, { status: code, json: { error } });

test('a person runs a command in their copy and finds the app where they left it', async ({ yak, page }) => {
    const { typed, sockets } = await host(yak, page);
    await openReview(yak);
    await frame(page).getByRole('button', { name: 'Settings' }).click();

    await tab(page, 'terminal').click();
    await connected(page);
    expect(yak.sentTo('POST', sessions).map(({ body }) => body)).toEqual([{ side: 'head' }]);
    await expect(page.getByTestId('review-terminal-side')).toHaveText('Your copy with this change');
    await expect(screen(page)).toContainText('Changes in this copy are not saved to the pull request.');
    await screen(page).click();
    await page.keyboard.type('php artisan plants:send-reminders\r');
    await expect.poll(() => typed.join('')).toContain('plants:send-reminders\r');

    await tab(page, 'app').click();
    await expect(frame(page).getByText('Remind me')).toBeVisible();
    await tab(page, 'terminal').click();
    await connected(page);
    expect(sockets).toHaveLength(1);
});

test('keys go to the shell and not to the page, and Escape then Tab leaves the terminal', async ({ yak, page }) => {
    const { typed } = await host(yak, page);
    await openReview(yak);
    await tab(page, 'terminal').click();
    await connected(page);
    await screen(page).click();

    for (const key of ['n', 'v', '?', 'Control+k', 'Control+p', 'Control+Shift+Enter', 'Tab']) {
        await page.keyboard.press(key);
    }
    await expect.poll(() => typed.join('')).toContain('nv?\x0b\x10');
    await expect.poll(() => typed.join('')).toContain('\t');
    // The terminal lets keys with Command pass, and only the page itself can leave those to the shell.
    await page.keyboard.press('Meta+k');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('[data-command-palette]')).toHaveCount(0);
    await expect(tab(page, 'terminal')).toHaveAttribute('aria-selected', 'true');
    await expect(tab(page, 'terminal')).not.toBeFocused();

    await page.keyboard.press('Escape');
    await page.keyboard.press('Tab');
    await expect(tab(page, 'terminal')).toBeFocused();
    await page.keyboard.press('?');
    await expect(page.getByRole('dialog')).toContainText('Leave the terminal');
});

test('the copy before this change has shells of its own, and those of the other copy keep running', async ({ yak, page }) => {
    const { sockets } = await host(yak, page);
    const state = await openReview(yak, (now) => {
        now.copies.base = { ...now.copies.head, host: 't-before.yak.example.com' };
    });
    await tab(page, 'terminal').click();
    await connected(page);

    await page.getByTestId('review-terminal').getByRole('button', { name: 'Before' }).click();
    await expect(page.getByTestId('review-terminal-side')).toHaveText('Your copy before this change');
    await connected(page);
    expect(yak.sentTo('POST', sessions).map(({ body }) => body.side)).toEqual(['head', 'base']);

    await page.getByTestId('review-terminal').getByRole('button', { name: 'After' }).click();
    await connected(page);
    expect(sockets).toHaveLength(2);

    state.copies.base.state = 'asleep';
    await page.getByTestId('review-terminal').getByRole('button', { name: 'Before' }).click();
    await nextPoll(page);
    await expect(page.getByTestId('review-terminal-base-away')).toContainText('is asleep');
    await page.getByRole('button', { name: 'Wake it up' }).click();
    await expect.poll(() => yak.sentTo('POST', `${address}/app`).at(-1)?.body).toMatchObject({ side: 'base' });

    state.copies.base = null;
    await nextPoll(page);
    await expect(page.getByTestId('review-terminal-base-away')).toContainText('was removed');
});

test('with one copy there is nothing to choose', async ({ yak, page }) => {
    await host(yak, page);
    await openReview(yak);
    await tab(page, 'terminal').click();
    await connected(page);
    await expect(page.getByRole('group', { name: 'The copy that the terminal opens in' })).toHaveCount(0);
});

test('a shell that nobody uses warns first, can be kept, and does not open again by itself', async ({ yak, page }) => {
    const { typed, sockets } = await host(yak, page);
    await openReview(yak);
    await tab(page, 'terminal').click();
    await connected(page);

    await page.clock.fastForward(24 * 60_000);
    await expect(page.getByTestId('terminal-closes-soon')).toHaveCount(0);
    await page.clock.fastForward(70_000);
    await page.clock.runFor(6_000);
    await expect(page.getByTestId('terminal-closes-soon')).toContainText('Your copy goes to sleep');
    await page.getByRole('button', { name: 'Keep it open' }).click();
    await expect(page.getByTestId('terminal-closes-soon')).toHaveCount(0);
    await expect.poll(() => typed.join('')).toContain('{"type":"ping"}');

    await sockets[0].close({ code: 4408 });
    await expect(page.getByTestId('terminal-lost')).toContainText('nobody typed for 30 minutes');
    await page.clock.fastForward(120_000);
    expect(yak.sentTo('POST', sessions)).toHaveLength(1);
    await page.getByTestId('terminal-reconnect').click();
    await connected(page);
});

test('a dropped connection opens again by itself', async ({ yak, page }) => {
    const { sockets } = await host(yak, page);
    await openReview(yak);
    await tab(page, 'terminal').click();
    await connected(page);

    await sockets[0].close({ code: 1011 });
    await expect(page.getByTestId('terminal-lost')).toBeVisible();
    await page.clock.runFor(5_000);
    await connected(page);
    expect(sockets).toHaveLength(2);
});

test('after the computer was offline, a dropped shell opens again and an ended one does not', async ({ yak, page, context }) => {
    // The timer that tries again must not be what opens the shell here.
    await page.addInitScript(() => Object.assign(window, { __yakTerminalBackoff: [600_000] }));
    const { sockets } = await host(yak, page);
    await openReview(yak);
    await tab(page, 'terminal').click();
    await connected(page);
    const goOfflineAndBack = async (): Promise<void> => {
        await context.setOffline(true);
        await expect(page.getByTestId('review-terminal')).toContainText('You are offline.');
        await context.setOffline(false);
        await expect(page.getByTestId('review-terminal')).not.toContainText('You are offline.');
    };

    sockets[0].send(JSON.stringify({ type: 'exit', code: 0 }));
    await sockets[0].close({ code: 1000 });
    await expect(status(page)).toHaveAttribute('data-state', 'lost');
    await goOfflineAndBack();
    await page.clock.runFor(10_000);
    expect(yak.sentTo('POST', sessions)).toHaveLength(1);

    await page.getByTestId('terminal-reconnect').click();
    await connected(page);
    await context.setOffline(true);
    await sockets[1].close({ code: 1011 });
    await expect(status(page)).toHaveAttribute('data-state', 'lost');
    await context.setOffline(false);
    await connected(page);
    expect(sockets).toHaveLength(3);
});

test('a copy that slept says that the earlier shells ended, and opens a new one', async ({ yak, page }) => {
    const { sockets } = await host(yak, page);
    const state = await openReview(yak);
    await tab(page, 'terminal').click();
    await connected(page);

    Object.assign(state.copies.head, { state: 'starting', step: 'copy', hadShell: true });
    await nextPoll(page);
    await expect(page.getByTestId('review-terminal')).toContainText('The shells you had open ended.');
    Object.assign(state.copies.head, { state: 'starting', step: 'probe' });
    await page.clock.runFor(2_500);
    await connected(page);
    expect(sockets).toHaveLength(2);
});

test('the person reads what goes away before the copy starts over', async ({ yak, page }) => {
    await host(yak, page);
    const state = await openReview(yak, (now) => {
        now.copies.head.hasNewCommits = true;
    });
    await tab(page, 'terminal').click();
    await connected(page);
    await expect(page.getByTestId('review-terminal').getByTestId('review-copy-new-commits')).not.toContainText('ends your open shells');

    Object.assign(state.copies.head, { hadShell: true, startsOver: true });
    await nextPoll(page);
    await expect(page.getByTestId('review-terminal').getByTestId('review-copy-new-commits')).toContainText('That ends your open shells and starts with clean data');
    await tab(page, 'app').click();
    await expect(page.getByTestId('review-cases-clean-data')).toContainText('goes away and your open shells end');
});

test('a wait for the sandbox ends by itself', async ({ yak, page }) => {
    await host(yak, page);
    let asked = 0;
    yak.answer('POST', sessions, () => (++asked < 3 ? { status: 202, json: { state: 'waiting', limit: null, restoring: false } } : { json: { url: 'wss://bridge.example.test/terminal/ws?token=head' } }));
    await openReview(yak, (state) => Object.assign(state.copies.head, { state: 'starting', step: 'probe' }));
    await tab(page, 'terminal').click();
    await expect(page.getByTestId('terminal-waiting')).toContainText('Getting the sandbox ready');
    await page.clock.runFor(5_000);
    await connected(page);
});

test('a refused shell says why', async ({ yak, page }) => {
    await openReview(yak);
    refuse(yak, 'not_found', 404);
    await tab(page, 'terminal').click();
    await expect(page.getByTestId('terminal-unavailable')).toContainText('You cannot open this copy any more.');
    refuse(yak, 'copy_removed');
    await page.getByTestId('terminal-reconnect').click();
    await expect(page.getByTestId('terminal-unavailable')).toContainText('Your copy was removed.');
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the terminal has a row of keys', async ({ yak, page }) => {
        const { typed } = await host(yak, page);
        await openReview(yak);
        await tab(page, 'terminal').tap();
        await connected(page);
        await page.getByTestId('terminal-keyrow').getByRole('button', { name: 'Tab', exact: true }).tap();
        await expect.poll(() => typed.join('')).toContain('\t');
    });
});

/** Nothing of the terminal is wider than its room, in every state and size. With REVIEW_SHOTS each state is saved as a picture. */
type Setting = { copy?: Props; change?: (state: Props) => void; before?: (yak: Yak) => void; act?: (page: Page, sockets: WebSocketRoute[]) => Promise<void>; shows: string | RegExp };
const waits = (limit: string | null) => (yak: Yak): void => yak.answer('POST', sessions, { status: 202, json: { state: 'waiting', limit, restoring: false } });
const settings: Record<string, Setting> = {
    '01-open': {
        shows: 'Connected',
        act: async (_page, sockets) => sockets[0].send(Buffer.from('docker compose exec app php artisan plants:send-reminders\r\nSent 1 reminder for Monstera.\r\nsam@copy:/workspace$ ')),
    },
    '02-open-before-this-change': {
        change: (state) => (state.copies.base = { ...state.copies.head }),
        act: async (page) => page.getByTestId('review-terminal').getByRole('button', { name: 'Before' }).click(),
        shows: 'Your copy before this change',
    },
    '03-copy-starts': { copy: { state: 'starting', step: 'copy', sha: null, startedAt: 1772443800 }, shows: 'Your copy is starting' },
    '04-sandbox-gets-ready': { copy: { state: 'starting', step: 'probe' }, before: waits(null), shows: 'Getting the sandbox ready' },
    '05-open-after-a-failed-start': { copy: { state: 'failed', code: 'start_failed', reason: 'No answer on port 8000' }, shows: 'The app in this copy did not start' },
    '06-no-free-place': { copy: { state: 'waiting', code: 'waiting' }, shows: 'Every place for a running copy is taken' },
    '07-no-free-place-for-a-failed-copy': { copy: { state: 'failed', code: 'start_failed' }, before: waits('review_places'), shows: 'Every place for a running copy is taken' },
    '08-wakes-up': { copy: { state: 'starting', step: 'copy', hadShell: true, startedAt: 1772443800 }, shows: 'The shells you had open ended' },
    '09-connection-lost': { shows: 'The terminal lost its connection', act: async (_page, sockets) => sockets[0].close({ code: 1011 }) },
    '10-closes-soon': { shows: 'This shell closes in 5 minutes', act: async (page) => page.clock.fastForward(25.5 * 60_000) },
    '11-closed-unused': { shows: 'nobody typed for 30 minutes', act: async (_page, sockets) => sockets[0].close({ code: 4408 }) },
    '12-offline': { shows: 'The terminal connects again when you are back', act: async (page) => page.context().setOffline(true) },
    '13-new-commits': { copy: { hasNewCommits: true, hadShell: true }, shows: 'That ends your open shells' },
    '14-copy-removed': { change: (state) => (state.copies.head = null), shows: 'Your copy was removed' },
    '15-pull-request-closed': { copy: { state: 'failed', code: 'closed', reason: 'This pull request is closed, so Yak removed its running copies.' }, shows: 'This pull request is closed' },
    '16-pull-request-refused': { copy: { state: 'failed', code: 'refused', reason: 'This pull request comes from a fork.' }, shows: 'Yak does not run this pull request' },
    '17-no-recipe': { copy: { state: 'failed', code: 'no_recipe' }, shows: 'Yak does not know how to run this app' },
    '18-no-running-copies-here': { change: (state) => Object.assign(state, { canRun: false, copies: { head: null, base: null } }), shows: 'Previews are not set up on this Yak' },
    '19-access-ended': { shows: 'The connection was refused', act: async (_page, sockets) => sockets[0].close({ code: 4403 }) },
};

for (const [width, height] of [[1360, 860], [900, 800], [390, 844]]) {
    for (const colorScheme of ['light', 'dark'] as const) {
        test.describe(`at ${width} px, ${colorScheme}`, () => {
            test.use({ viewport: { width, height }, colorScheme });

            for (const [name, { copy, change, before, act, shows }] of Object.entries(settings)) {
                test(`the terminal fits: ${name}`, async ({ yak, page }) => {
                    const { sockets } = await host(yak, page);
                    before?.(yak);
                    await openReview(yak, (state) => {
                        Object.assign(state.copies.head, copy);
                        change?.(state);
                    });
                    await tab(page, 'terminal').click();
                    if (act !== undefined) {
                        await connected(page);
                        await act(page, sockets);
                        await page.clock.runFor(name === '10-closes-soon' ? 6_000 : 100);
                    }
                    const panel = page.getByTestId('review-terminal').or(page.getByTestId('review-cannot-run')).filter({ visible: true }).first();
                    await expect(panel).toContainText(shows);
                    const box = (await panel.boundingBox())!;
                    expect(box.x + box.width).toBeLessThanOrEqual(width);
                    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
                    if (process.env.REVIEW_SHOTS) {
                        mkdirSync(process.env.REVIEW_SHOTS, { recursive: true });
                        await page.screenshot({ path: `${process.env.REVIEW_SHOTS}/${name}-${width}-${colorScheme}.png` });
                    }
                });
            }
        });
    }
}
