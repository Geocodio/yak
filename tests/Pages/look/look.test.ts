import type { Page } from 'playwright/test';
import { composeLook } from '../../../resources/js/look/look.ts';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { answerPaletteSearch, openPalette } from '../shell/helpers.ts';
import type { LookChoice, LookView } from '../../../resources/js/types/look.ts';

const { parts } = savedPage('settings/look').props;
const look = (choice: Partial<LookChoice> = {}) => composeLook({ theme: 'yak', font: 'plex', mode: 'system', ...choice }, parts);
const forest = look({ theme: 'forest' });
const FOREST_BACKGROUND = 'rgb(10, 18, 12)';
const TODAY = 'rgb(251, 251, 252)';

/** The server saves a look: the answer carries the new one and the one before, and later pages carry the new one. */
function answerSaves(yak: Yak): void {
    let saved = look();
    const save = (next: typeof saved) => {
        const previous = saved;
        saved = next;
        yak.serve('settings/look', (props) => {
            props.saved = next;
        });

        return { json: { look: next, previous } };
    };
    yak.answer('PATCH', '/settings/look', ({ body }) => save(look({ ...saved, ...body })));
    yak.answer('DELETE', '/settings/look', () => save(look()));
}

async function pickInPalette(page: Page, theme: string): Promise<void> {
    await openPalette(page);
    await page.getByTestId('app-palette').fill(theme);
    await page.getByTestId(`palette-action-look-theme-${theme}`).click();
    await expect(page.getByTestId('app-palette')).toHaveCount(0);
}

test.describe('on a computer in light mode', () => {
    // An emulated scheme would also reach into frames and hide what `color-scheme` on the page does there.
    test.use({ colorScheme: null });

    test('a dark theme makes the page, the terminal and a framed page dark', async ({ yak, page }) => {
        yak.answer('POST', '/threads/thread01/terminal-sessions', { json: { url: 'wss://bridge.example.test/terminal/ws?token=one' } });
        await page.routeWebSocket(/terminal\/ws/, (socket) => socket.send(Buffer.from('$ ')));
        yak.answer('GET', 'http://files.test/report.html', {
            contentType: 'text/html',
            body: '<style>body { background: #fff } @media (prefers-color-scheme: dark) { body { background: #000 } }</style><body>Report</body>',
        });
        await yak.open('thread/changes/terminal', (props) => {
            props.look = forest;
        });

        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
        await expect(page.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);

        await page.getByTestId('thread-dock-toggle-terminal').click();
        await expect(page.getByTestId('terminal-view').locator('.xterm-scrollable-element')).toHaveCSS('background-color', 'rgb(29, 38, 31)');

        await page.evaluate(() => {
            const frame = document.createElement('iframe');
            frame.src = 'http://files.test/report.html';
            frame.name = 'report';
            document.body.append(frame);
        });
        await expect(page.frameLocator('iframe[name="report"]').locator('body')).toHaveCSS('background-color', 'rgb(0, 0, 0)');
    });

    test('an open terminal takes a new theme at once', async ({ yak, page }) => {
        answerSaves(yak);
        yak.answer('POST', '/threads/thread01/terminal-sessions', { json: { url: 'wss://bridge.example.test/terminal/ws?token=one' } });
        await page.routeWebSocket(/terminal\/ws/, (socket) => socket.send(Buffer.from('$ ')));
        await yak.open('thread/changes/terminal');
        await page.getByTestId('thread-dock-toggle-terminal').click();
        const terminal = page.getByTestId('terminal-view').locator('.xterm-scrollable-element');
        await expect(terminal).toHaveCSS('background-color', 'rgb(238, 240, 242)');

        await pickInPalette(page, 'volt');
        await expect(terminal).toHaveCSS('background-color', 'rgb(30, 39, 19)');
        // Another theme of the same side: light or dark does not change, the colors do.
        await pickInPalette(page, 'forest');
        await expect(terminal).toHaveCSS('background-color', 'rgb(29, 38, 31)');
    });

    test('an open chart takes a new theme at once', async ({ yak, page }) => {
        answerSaves(yak);
        await yak.open('analytics/index');
        const label = (color: string) => page.locator(`svg text[fill="${color}"]`).first();
        await expect(label('#9598a1')).toBeAttached();

        await pickInPalette(page, 'volt');
        await expect(label('#6a6f66')).toBeAttached();
        await pickInPalette(page, 'forest');
        await expect(label('#696f6b')).toBeAttached();
        await expect(label('#6a6f66')).toHaveCount(0);
    });

    test('colors with a fixed meaning take the dark side of a dark theme', async ({ yak, page }) => {
        const values = () => page.evaluate(() => ['--risk-low-ink', '--defcon-1-fill', '--composer-shadow'].map((name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim()));
        await yak.open('settings/look');
        const light = await values();

        await page.getByTestId('look-theme-forest').click();
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
        const dark = await values();
        await page.getByTestId('look-theme-sand').click();
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

        expect(dark.filter((value, index) => value === '' || value === light[index])).toEqual([]);
        expect(await values()).toEqual(light);
    });
});

test('a look on trial stays in the tab until it is kept, and a failed save says so', async ({ yak, page }) => {
    answerSaves(yak);
    yak.serve('settings/profile');
    await yak.open('settings/look');
    const bar = page.getByTestId('look-bar');
    const body = page.locator('body');
    await expect(page.getByTestId('look-reset')).toBeDisabled();
    await expect(body).toHaveCSS('background-color', TODAY);

    // Trying: every page of the tab, nothing sent.
    await page.getByTestId('look-theme-forest').click();
    await expect(body).toHaveCSS('background-color', FOREST_BACKGROUND);
    await expect(bar).toContainText('You are trying this look. Only this tab shows it.');
    await expect(page.getByTestId('look-mode')).toHaveAttribute('inert', '');
    await expect(page.getByText('Forest sets this: it is always dark. Your choice counts again with Yak.')).toBeVisible();
    await page.getByRole('link', { name: 'Profile', exact: true }).click();
    await expect(page.getByTestId('github-account-card')).toBeVisible();
    await expect(body).toHaveCSS('background-color', FOREST_BACKGROUND);
    await expect(bar).toBeVisible();
    expect(yak.sentTo('PATCH', '/settings/look')).toHaveLength(0);

    await page.getByTestId('look-keep').click();
    await expect(bar).toContainText('This is your look now, on all your devices.');
    expect((await yak.waitForSent('PATCH', '/settings/look')).body).toEqual({ theme: 'forest' });

    // Go back, and a reload, bring the kept look back.
    await page.goBack();
    await page.getByTestId('look-theme-volt').click();
    await expect(body).not.toHaveCSS('background-color', FOREST_BACKGROUND);
    await bar.getByRole('button', { name: 'Go back' }).click();
    await expect(body).toHaveCSS('background-color', FOREST_BACKGROUND);
    await expect(bar).toHaveCount(0);
    await page.getByRole('radio', { name: 'Inter', exact: true }).click();
    await page.reload();
    await expect(body).toHaveCSS('background-color', FOREST_BACKGROUND);
    await expect(body).not.toHaveCSS('font-family', /Inter/);
    await expect(bar).toHaveCount(0);

    // Reset saves at once, and Undo brings the look back.
    await page.getByTestId('look-reset').click();
    await expect(bar).toContainText('Theme, font and light or dark are back to the start.');
    await expect(body).toHaveCSS('background-color', TODAY);
    await page.getByTestId('look-undo').click();
    await expect(body).toHaveCSS('background-color', FOREST_BACKGROUND);
    await expect(bar).toHaveCount(0);

    // A failed save keeps the trial on screen. A refusal for a newer version says why.
    yak.answer('PATCH', '/settings/look', { status: 500, json: { message: 'Server Error' } });
    await page.getByTestId('look-theme-slate').click();
    await page.getByTestId('look-keep').click();
    await expect(bar.getByRole('alert')).toContainText('Yak could not save your look. You still see it in this tab.');
    await expect(body).toHaveCSS('background-color', 'rgb(248, 251, 255)');
    yak.answer('PATCH', '/settings/look', { status: 409, json: { message: 'A newer version of Yak saved your look. Reload the page and try again.' } });
    await bar.getByRole('button', { name: 'Try again' }).click();
    await expect(bar.getByRole('alert')).toContainText('A newer version of Yak saved your look. Reload the page and try again.');
    await bar.getByRole('button', { name: 'Go back' }).click();
    await expect(body).toHaveCSS('background-color', FOREST_BACKGROUND);
});

test('a theme picked in the command palette is saved at once, with Undo', async ({ yak, page }) => {
    answerSaves(yak);
    await yak.open('settings/look');

    await openPalette(page);
    await page.getByTestId('app-palette').fill('neon');
    await page.getByTestId('palette-action-look-theme-neon').click();

    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.getByTestId('look-bar')).toHaveCount(0);
    expect((await yak.waitForSent('PATCH', '/settings/look')).body).toEqual({ theme: 'neon' });
    await page.getByLabel('Notifications').getByRole('button', { name: 'Undo' }).click();
    expect((await yak.waitForSent('PATCH', '/settings/look', 2)).body).toEqual({ theme: 'yak' });
    await expect(page.locator('body')).toHaveCSS('background-color', TODAY);
});

test('a look picked in this tab reaches the frame of a sub-thread', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    answerSaves(yak);
    yak.serve('thread/families/sub-thread');
    await yak.open('thread/families/pull-requests', undefined, '/threads/thread01#panel=thread:cd000001');
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');
    await expect(frame.getByTestId('thread-composer-input')).toBeVisible();

    await openPalette(page);
    await page.getByTestId('app-palette').fill('forest');
    await page.getByTestId('palette-action-look-theme-forest').click();

    await expect(frame.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(frame.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);
});

test('a sub-thread opened while a look is on trial shows that look', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.serve('thread/families/sub-thread');
    yak.serve('settings/look');
    await yak.open('thread/families/pull-requests');
    await openPalette(page);
    await page.getByTestId('app-palette').fill('look settings');
    await page.getByTestId('palette-action-look-settings').click();
    await page.getByTestId('look-theme-forest').click();
    await page.goBack();
    await expect(page.getByTestId('thread-composer-input')).toBeVisible();
    await page.evaluate(() => { window.location.hash = 'panel=thread:cd000001'; });
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');

    await expect(frame.getByTestId('thread-composer-input')).toBeVisible();
    await expect(frame.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);
});

test('a palette pick that fails while the bar is saving leaves the bar usable', async ({ yak, page }) => {
    answerSaves(yak);
    await yak.open('settings/look');
    let finishKeeping = (): void => undefined;
    const isKept = new Promise<void>((resolve) => { finishKeeping = resolve; });
    yak.answer('PATCH', '/settings/look', async ({ body }) => {
        if (body.theme === 'neon') {
            return { status: 500, json: { message: 'Server Error' } };
        }
        await isKept;

        return { json: { look: forest, previous: look() } };
    });
    await page.getByTestId('look-theme-forest').click();
    await page.getByTestId('look-keep').click();
    await yak.waitForSent('PATCH', '/settings/look');
    await openPalette(page);
    await page.getByTestId('app-palette').fill('neon');
    await page.getByTestId('palette-action-look-theme-neon').click();
    finishKeeping();

    await expect(page.getByLabel('Notifications')).toContainText('Yak could not save your look.');
    await expect(page.getByTestId('look-bar')).toContainText('This is your look now, on all your devices.');
    await expect(page.getByTestId('look-undo')).toBeEnabled();
    await expect(page.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);
});

test('a visit that started before a save does not bring the old look back', async ({ yak, page }) => {
    answerSaves(yak);
    await yak.open('settings/look');
    let answerVisit = (): void => undefined;
    const isAnswered = new Promise<void>((resolve) => { answerVisit = resolve; });
    const profile = savedPage('settings/profile');
    yak.answer('GET', '/settings/profile', async () => {
        await isAnswered;

        return { json: profile, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    });
    await page.getByTestId('look-theme-forest').click();
    await page.getByRole('link', { name: 'Profile', exact: true }).click();
    await yak.waitForSent('GET', '/settings/profile');
    await page.getByTestId('look-keep').click();
    await expect(page.getByTestId('look-bar')).toContainText('This is your look now, on all your devices.');
    answerVisit();

    await expect(page.getByTestId('github-account-card')).toBeVisible();
    await expect(page.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);
});

test('the bar keeps its Undo when the page reads itself again, and leaves with the page', async ({ yak, page }) => {
    answerSaves(yak);
    await yak.open('thread/working');
    yak.serve('settings/look');
    await openPalette(page);
    await page.getByTestId('app-palette').fill('look settings');
    await page.getByTestId('palette-action-look-settings').click();
    await page.getByTestId('look-theme-forest').click();
    await page.goBack();
    await page.getByTestId('look-keep').click();
    const bar = page.getByTestId('look-bar');
    await expect(bar).toContainText('This is your look now, on all your devices.');
    yak.props.look = forest;
    const reads = yak.sentTo('GET', '/threads/thread01').length;

    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'changed' });
    await yak.waitForSent('GET', '/threads/thread01', reads + 1);
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    await expect(page.getByTestId('look-undo')).toBeVisible();
    await openPalette(page);
    await page.getByTestId('app-palette').fill('look settings');
    await page.getByTestId('palette-action-look-settings').click();
    await expect(page.getByTestId('look-reset')).toBeVisible();
    await expect(bar).toHaveCount(0);
});

test('keeping plain Yak changes the theme only, so a font from another device stays', async ({ yak, page }) => {
    const inter = look({ font: 'inter' });
    yak.answer('PATCH', '/settings/look', { json: { look: inter, previous: look({ theme: 'forest', font: 'inter' }) } });
    await yak.open('settings/look', (props) => {
        props.saved = forest;
    });

    await page.getByTestId('look-theme-yak').click();
    await page.getByTestId('look-keep').click();

    await expect(page.getByTestId('look-bar')).toContainText('This is your look now, on all your devices.');
    expect((await yak.waitForSent('PATCH', '/settings/look')).body).toEqual({ theme: 'yak' });
    expect(yak.sentTo('DELETE', '/settings/look')).toHaveLength(0);
    await expect(page.locator('body')).toHaveCSS('font-family', /Inter/);
});

test('?look=classic on a thread also covers the sub-thread beside it', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.serve('thread/families/sub-thread', (props) => {
        props.look = forest;
    });
    await yak.open('thread/families/pull-requests', undefined, '/threads/thread01?look=classic#panel=thread:cd000001');
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');

    await expect(frame.getByTestId('thread-composer-input')).toBeVisible();
    await expect(frame.locator('body')).toHaveCSS('background-color', TODAY);
    await expect(frame.locator('html')).not.toHaveAttribute('data-theme');
});

test('a word that finds a thread and a theme leads to the thread, not to a saved theme', async ({ yak, page }) => {
    await yak.open('shell/palette');
    yak.answers['/palette/search?query=yak'] = yak.answers['/palette/search?query=invoice'];
    answerPaletteSearch(yak);
    await openPalette(page);

    await page.getByTestId('app-palette').fill('yak');
    await expect(page.getByTestId('palette-action-thread:invoice1')).toBeVisible();
    await expect(page.getByTestId('palette-action-look-theme-yak')).toBeVisible();
    const rows = await page.getByTestId(/^palette-action-/).evaluateAll((elements) => elements.map((element) => element.getAttribute('data-testid')));
    expect(rows.indexOf('palette-action-thread:invoice1')).toBeLessThan(rows.indexOf('palette-action-look-theme-yak'));
    await page.getByTestId('palette-action-thread:invoice1').click();

    await yak.waitForSent('GET', '/threads/invoice1');
    expect(yak.sentTo('PATCH', '/settings/look')).toHaveLength(0);
});

for (const word of ['app', 'color']) {
    test(`typing ${word} in the command palette offers no theme`, async ({ yak, page }) => {
        await yak.open('shell/palette');
        await openPalette(page);

        await page.getByTestId('app-palette').fill('theme');
        await expect(page.getByTestId('palette-action-look-theme-yak')).toBeVisible();
        await page.getByTestId('app-palette').fill(word);

        await expect(page.locator('[data-testid^="palette-action-look-theme-"]')).toHaveCount(0);
    });
}

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    const reviewsPage = (saved?: LookView) => {
        const { props, ...rest } = savedPage('reviews/list');

        return { json: { ...rest, props: saved === undefined ? props : { ...props, look: saved } }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    };
    const reviewsTab = (page: Page) => page.getByRole('link', { name: 'Reviews', exact: true });

    /** Opens the Look page with the Reviews page loaded ahead but not answered, and keeps Forest meanwhile. */
    async function keepForestBeside(yak: Yak, page: Page): Promise<{ answerOldPage: () => void }> {
        answerSaves(yak);
        let answerOldPage = (): void => undefined;
        const isAnswered = new Promise<void>((resolve) => { answerOldPage = resolve; });
        yak.answer('GET', '/reviews', async () => {
            await isAnswered;

            return reviewsPage();
        });
        await yak.open('settings/look');
        await yak.waitForSent('GET', '/reviews');
        await page.getByTestId('look-theme-forest').click();
        await page.getByTestId('look-keep').click();
        await expect(page.getByTestId('look-bar')).toContainText('This is your look now, on all your devices.');

        return { answerOldPage };
    }

    test('a tab page loaded ahead of a save does not bring the old look back', async ({ yak, page }) => {
        const { answerOldPage } = await keepForestBeside(yak, page);

        await reviewsTab(page).click();
        answerOldPage();

        await expect(page).toHaveURL(/\/reviews$/);
        await expect(page.getByTestId('look-bar')).toHaveCount(0);
        await expect(page.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);
        expect(yak.sentTo('GET', '/reviews')).toHaveLength(1);
    });

    test('an old tab page that is shown while a fresh one loads does not bring the old look back', async ({ yak, page }) => {
        const { answerOldPage } = await keepForestBeside(yak, page);
        const oldPage = page.waitForResponse('**/reviews');
        answerOldPage();
        await (await oldPage).finished();
        // From 30 seconds on, a press on the tab loads the page again while the click shows the one it has.
        await page.clock.runFor(31_000);
        yak.answer('GET', '/reviews', () => new Promise(() => undefined));

        await reviewsTab(page).click();

        await expect(page).toHaveURL(/\/reviews$/);
        await expect(page.getByTestId('look-bar')).toHaveCount(0);
        await expect(page.locator('body')).toHaveCSS('background-color', FOREST_BACKGROUND);
        expect(yak.sentTo('GET', '/reviews')).toHaveLength(2);
    });

    test('a tab page loaded ahead after a save brings a look saved on another device', async ({ yak, page }) => {
        answerSaves(yak);
        yak.answer('GET', '/reviews', () => reviewsPage());
        await yak.open('settings/look');
        await page.getByTestId('look-theme-forest').click();
        await page.getByTestId('look-keep').click();
        await expect(page.getByTestId('look-bar')).toContainText('This is your look now, on all your devices.');
        yak.answer('GET', '/reviews', () => reviewsPage(look({ theme: 'sand' })));

        await reviewsTab(page).click();

        await expect(page).toHaveURL(/\/reviews$/);
        await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(254, 251, 244)');
    });
});
