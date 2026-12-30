import { PALETTE_KEYS, SHORTCUTS } from '../../../resources/js/commandPalette/shortcuts.ts';
import { expect, savedPage, test } from '../support/yak.ts';
import { openPalette, recordWindowOpenCalls } from './helpers.ts';

/** The saved start screen holds the data that the new-thread dialog asks for. */
function dialogData(props: Record<string, unknown>): void {
    const { repos, picker, defaultRepo } = savedPage('home/start').props;
    props.newThread = { repos, picker, defaultRepo, lastPicks: null };
}

const keyAtBody = (key: string, repeat: boolean) => `document.body.dispatchEvent(new KeyboardEvent('keydown', { key: ${JSON.stringify(key)}, shiftKey: ${key === '?'}, repeat: ${repeat}, bubbles: true }))`;

test('Cmd+Shift+O opens the new thread dialog', async ({ yak, page }) => {
    await yak.open('home/start', dialogData);

    await page.keyboard.press('Meta+Shift+o');

    await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
});

test('the question mark opens a dialog that lists every entry in the table', async ({ yak, page }) => {
    await yak.open('home/start');

    await page.keyboard.press('?');

    const dialog = page.getByTestId('shortcuts-dialog');
    await expect(dialog).toBeVisible();
    for (const [id, { label, group }] of Object.entries(SHORTCUTS)) {
        await expect(page.getByTestId(`shortcut-${id}`)).toContainText(label);
        await expect(dialog.getByRole('heading', { name: group, exact: true })).toBeVisible();
    }
    for (const { label } of PALETTE_KEYS) {
        await expect(dialog).toContainText(label);
    }
    await expect(dialog.getByRole('heading', { name: 'In the palette' })).toBeVisible();
});

test('G then H goes to Home', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    yak.serve('home/start');

    await page.keyboard.press('g');
    await page.keyboard.press('h');

    await expect(page).toHaveURL('http://yak.test/');
});

test('G then P on a thread page opens the preview, and away from a thread it does nothing', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    const opened = await recordWindowOpenCalls(page);

    await page.keyboard.press('g');
    await page.keyboard.press('p');

    await expect.poll(async () => (await opened()).at(-1)).toEqual(['https://login.yak.example.com/', '_blank', 'noopener']);

    await yak.open('home/start');
    const openedAtHome = await recordWindowOpenCalls(page);
    await page.keyboard.press('g');
    await page.keyboard.press('p');
    // The same keys on a thread page opened the preview at once, so a moment on the clock is enough to see that none does here.
    await page.clock.fastForward(1000);

    expect(await openedAtHome()).toEqual([]);
    expect(new URL(page.url()).pathname).toBe('/');
});

test('a hotkey typed in an input types the character and runs nothing', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    yak.answer('GET', '/threads/thread01/files', () => ({ json: yak.answers['/threads/thread01/files?scope=repo&path='] }));
    yak.answer('GET', '/threads/thread01/files/content', () => ({ json: { state: 'ready', canEdit: true, path: 'alpha.txt', sha256: 'a', size: 6, isBinary: false, isTooLarge: false, content: 'alpha\n', headContent: null, language: 'text' } }));

    const composer = page.getByTestId('thread-composer-input');
    await composer.click();
    await page.keyboard.type('?');

    await expect(composer).toHaveValue('?');
    await expect(page.getByTestId('shortcuts-dialog')).toHaveCount(0);

    // The same in the code editor, which a person reaches through the palette.
    await openPalette(page);
    await page.getByTestId('app-palette').fill('open file');
    await expect(page.getByTestId('palette-action-thread-open-file')).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('palette-step')).toBeVisible();
    await page.getByTestId('app-palette').fill('alpha');
    // The file list comes from the server, and an Enter before it arrives has nothing to open.
    await expect(page.getByRole('dialog')).toContainText('alpha.txt');
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('files-open-path')).toContainText('alpha.txt');
    await page.locator('.cm-content').click();
    await page.keyboard.type('?');

    await expect(page.locator('.cm-content')).toContainText('?');
    await expect(page.getByTestId('shortcuts-dialog')).toHaveCount(0);
});

test('Cmd+K opens the palette while focus is in the composer', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');

    await page.getByTestId('thread-composer-input').click();
    await page.keyboard.press('Meta+k');

    await expect(page.getByTestId('app-palette')).toBeVisible();
});

test('Cmd+Shift+O opens the new thread dialog while focus is in the composer, and keeps the text in it', async ({ yak, page }) => {
    await yak.open('thread/shell-stack', dialogData);
    const composer = page.getByTestId('thread-composer-input');
    await composer.click();
    await page.keyboard.type('half a reply');

    await page.keyboard.press('Meta+Shift+o');
    const description = page.getByTestId('new-thread-dialog').getByTestId('start-thread-description');
    await expect(description).toBeFocused();
    await page.keyboard.type('fix the login page');

    // Pressed again, it leaves the open dialog and its text alone.
    await page.keyboard.press('Meta+Shift+o');
    await expect(description).toHaveValue('fix the login page');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('new-thread-dialog')).toHaveCount(0);
    await expect(composer).toHaveValue('half a reply');
});

test('Cmd+Shift+O works while the card with the newest feature shows in the corner', async ({ yak, page }) => {
    await yak.open('home/start', (props) => {
        dialogData(props);
        props.changelogPopout = { title: 'Example feature gamma', lineHtml: '<p>One point.</p>', imageUrl: null, link: null, moreCount: 0, releasedAt: '2026-12-12T00:00:00+00:00' };
    });
    await page.clock.fastForward(2100);
    await expect(page.getByTestId('whats-new')).toBeVisible();

    await page.keyboard.press('Meta+Shift+o');

    await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
});

test('the New thread button names its shortcut', async ({ yak, page }) => {
    await yak.open('home/start');

    await page.getByTestId('new-thread').first().hover();

    await expect(page.getByRole('tooltip')).toHaveText(/^New thread(⌘⇧|CtrlShift)O$/);
});

test('every button of the rail shows what it does and its keys, on hover and on focus', async ({ yak, page }) => {
    await yak.open('home/start');
    const tips = {
        'ask-yak': /^Talk to Yak(⌘|Ctrl)J$/,
        'rail-home': 'Go to homeG then H',
        'rail-threads': 'Hide threads[',
        'rail-reviews': 'Go to reviewsG then V',
        'rail-ideas': 'Go to ideasG then I',
        'rail-automations': 'Go to automationsG then U',
        'rail-observations': 'Go to observationsG then B',
        'rail-changelog': "See what's newG then W",
        'rail-settings': 'Open settingsG then ,',
        'rail-user': 'Your account',
    };

    for (const [id, text] of Object.entries(tips)) {
        await page.getByTestId(id).hover();
        await expect(page.getByRole('tooltip').filter({ hasText: text })).toBeVisible();
    }

    await page.mouse.move(900, 400);
    await expect(page.getByRole('tooltip')).toHaveCount(0);
    await page.getByTestId('rail-home').focus();
    await page.keyboard.press('Tab');
    await expect(page.getByRole('tooltip').filter({ hasText: 'Hide threads[' })).toBeVisible();

    // The menu of the account takes the place of its tooltip.
    await page.getByTestId('rail-user').click();
    await expect(page.getByRole('menu')).toBeVisible();
    await expect(page.getByRole('tooltip')).toHaveCount(0);
});

for (const [key, path] of [['v', '/reviews'], ['i', '/ideas'], ['u', '/automations'], ['b', '/observations/open'], ['w', '/changelog']]) {
    test(`G then ${key.toUpperCase()} goes to ${path}, also from a thread`, async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        const asked = page.waitForRequest((request) => new URL(request.url()).pathname === path);

        await page.keyboard.press('g');
        await page.keyboard.press(key);

        await asked;
    });
}

test('G then L shows the thread list and keeps it, and G then comma shows the settings', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    const press = async (key: string) => {
        await page.keyboard.press('g');
        await page.keyboard.press(key);
    };
    await expect(page.getByTestId('thread-list-panel')).toBeVisible();

    await press(',');
    await expect(page.getByTestId('section-panel-settings')).toBeVisible();
    await page.getByTestId('rail-threads').hover();
    await expect(page.getByRole('tooltip')).toHaveText('Go to threadsG then L');

    await press('l');
    await expect(page.getByTestId('thread-list-panel')).toBeVisible();
    await page.keyboard.press('[');
    await expect(page.getByTestId('sidebar-panel')).toHaveAttribute('aria-hidden', 'true');
    await press('l');
    await expect(page.getByTestId('sidebar-panel')).not.toHaveAttribute('aria-hidden', 'true');
    await press('l');
    await expect(page.getByTestId('sidebar-panel')).not.toHaveAttribute('aria-hidden', 'true');
});

test('a hotkey does nothing while a menu is open, or on a repeated keydown', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    await page.getByTestId('thread-menu').click();
    await expect(page.getByRole('menu')).toBeVisible();

    // Base UI stops a keydown at the menu itself, so the key comes from outside it, as with focus elsewhere on the page.
    await page.evaluate(keyAtBody('?', false));
    await page.clock.fastForward(1000);
    await expect(page.getByTestId('shortcuts-dialog')).toHaveCount(0);

    await page.keyboard.press('Escape');
    await expect(page.getByRole('menu')).toHaveCount(0);
    await page.evaluate(keyAtBody('?', true));
    await page.clock.fastForward(1000);
    await expect(page.getByTestId('shortcuts-dialog')).toHaveCount(0);

    // The same key without `repeat` shows that the page was ready to react to the first one.
    await page.evaluate(keyAtBody('?', false));
    await expect(page.getByTestId('shortcuts-dialog')).toBeVisible();
});

test('the slash key focuses the changed files filter without typing a slash', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    await page.getByTestId('thread-dock-toggle-files').click();
    await expect(page.getByTestId('changes-pane')).toBeVisible();
    await expect(page.getByTestId('changes-filter-hint')).toBeVisible();

    await page.keyboard.press('/');

    const filter = page.getByLabel('Filter files');
    await expect(filter).toBeFocused();
    await expect(filter).toHaveValue('');
});
