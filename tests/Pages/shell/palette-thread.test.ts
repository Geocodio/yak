import { expect, test } from '../support/yak.ts';
import { openPalette, recordWindowOpenCalls } from './helpers.ts';

const palette = (page: import('playwright/test').Page) => page.getByTestId('app-palette');
const action = (page: import('playwright/test').Page, id: string) => page.getByTestId(`palette-action-${id}`);

test.describe('on a thread page', () => {
    test('the empty palette starts with a This thread section', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await openPalette(page);

        await expect(page.getByRole('dialog')).toContainText('This thread');
        await expect(action(page, 'thread-show-files')).toBeVisible();
        const text = (await page.getByRole('dialog').innerText()).toLowerCase();
        expect(text.indexOf('this thread')).toBeGreaterThanOrEqual(0);
        expect(text.indexOf('this thread')).toBeLessThan(text.indexOf('create'));
    });

    test('preview and Enter open the preview address in a new window', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        const opened = await recordWindowOpenCalls(page);
        await openPalette(page);

        await palette(page).fill('preview');
        await page.keyboard.press('Enter');

        await expect(palette(page)).toHaveCount(0);
        expect((await opened()).at(-1)).toEqual(['https://login.yak.example.com/', '_blank', 'noopener']);
    });

    test('Show terminal opens the terminal panel', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await openPalette(page);

        await palette(page).fill('terminal');
        await page.keyboard.press('Enter');

        await expect(page.getByTestId('terminal-panel')).toBeVisible();
    });

    test('a view without a tab in the header opens from the palette too', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await openPalette(page);

        await palette(page).fill('subagents');
        await page.keyboard.press('Enter');

        await expect(palette(page)).toHaveCount(0);
        await expect(page.getByTestId('thread-dock-toggle-agents')).toHaveAttribute('aria-pressed', 'true');
    });

    test('Star thread and Remove star toggle the star', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        yak.answer('POST', '/threads/thread01/star', () => {
            yak.props.thread.isStarred = !yak.props.thread.isStarred;
        });

        await openPalette(page);
        await palette(page).fill('star thread');
        await page.keyboard.press('Enter');
        await yak.waitForSent('POST', '/threads/thread01/star');

        await openPalette(page);
        await palette(page).fill('remove star');
        await expect(action(page, 'thread-star')).toContainText('Remove star');
        await page.keyboard.press('Enter');
        await yak.waitForSent('POST', '/threads/thread01/star', 2);

        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-star')).toHaveText('Star thread');
    });

    test('Close thread asks first, does nothing on Cancel and closes after confirm', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await openPalette(page);

        await palette(page).fill('close thread');
        await page.keyboard.press('Enter');
        await expect(page.getByText('Close this thread?')).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).click();

        await expect(page.getByTestId('confirm-dialog')).toHaveCount(0);
        await expect(palette(page)).toBeVisible();
        expect(yak.sentTo('POST', '/threads/thread01/close')).toEqual([]);

        await page.keyboard.press('Enter');
        await page.getByTestId('palette-confirm-accept').click();

        await expect(palette(page)).toHaveCount(0);
        await yak.waitForSent('POST', '/threads/thread01/close');
    });

    test('a closed thread offers Delete but not Close, and Delete asks before it deletes', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', (props) => {
            props.thread.status = 'closed';
        });
        await openPalette(page);

        await palette(page).fill('thread');
        await expect(action(page, 'thread-delete')).toBeVisible();
        await expect(action(page, 'thread-close')).toHaveCount(0);

        await palette(page).fill('delete thread');
        await page.keyboard.press('Enter');
        await expect(page.getByText('Delete this thread?')).toBeVisible();
        await expect(page.getByText('Messages, files and sub-threads are removed for good.')).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(palette(page)).toBeVisible();
        expect(yak.sentTo('DELETE', '/threads/thread01')).toEqual([]);

        await page.keyboard.press('Enter');
        await page.getByTestId('palette-confirm-accept').click();

        await expect(palette(page)).toHaveCount(0);
        await yak.waitForSent('DELETE', '/threads/thread01');
    });

    test('Share is offered to the owner, and a team thread offers Make private', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', (props) => {
            props.thread.visibility = 'team';
        });
        await openPalette(page);

        await palette(page).fill('make private');
        await page.keyboard.press('Enter');
        await expect(page.getByText('Make this thread private?')).toBeVisible();
        await expect(page.getByText('Only you can see this thread. Nobody else can read its conversation, changes or details.')).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).click();

        await palette(page).fill('share');
        await page.keyboard.press('Enter');
        await expect(page.getByTestId('share-dialog')).toBeVisible();
    });

    test('a private thread has Share, and no one-step visibility change', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await openPalette(page);

        await palette(page).fill('team');

        await expect(action(page, 'thread-share')).toBeVisible();
        await expect(action(page, 'thread-make-visible')).toHaveCount(0);
        await expect(action(page, 'thread-make-private')).toHaveCount(0);
    });

    test('Share is absent for a viewer who is not the owner', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', (props) => {
            props.thread.visibility = 'team';
            props.thread.isOwner = false;
            props.thread.canShare = false;
        });
        await openPalette(page);

        await palette(page).fill('thread');
        await expect(action(page, 'thread-star')).toBeVisible();

        await expect(action(page, 'thread-share')).toHaveCount(0);
        await expect(action(page, 'thread-make-private')).toHaveCount(0);
    });

    test('Open file searches the file tree, keeps the input focused and opens the file in the files panel', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        yak.answer('GET', '/threads/thread01/files', () => ({ json: yak.answers['/threads/thread01/files?scope=repo&path='] }));
        yak.answer('GET', '/threads/thread01/files/content', () => ({ json: { state: 'ready', canEdit: true, path: 'beta.md', sha256: 'a', size: 7, isBinary: false, isTooLarge: false, content: '# beta\n', headContent: null, language: 'markdown' } }));
        await openPalette(page);

        await palette(page).fill('open file');
        await expect(action(page, 'thread-open-file')).toBeVisible();
        await page.keyboard.press('Enter');
        await expect(page.getByTestId('palette-step')).toBeVisible();
        await expect(palette(page)).toBeFocused();
        await expect(palette(page)).toHaveValue('');
        await expect(page.getByRole('dialog')).toContainText('alpha.txt');

        await page.keyboard.type('beta');
        await expect(page.getByRole('dialog')).not.toContainText('alpha.txt');
        await expect(page.getByRole('dialog')).toContainText('beta.md');
        await page.keyboard.press('Enter');

        await expect(palette(page)).toHaveCount(0);
        await expect(page.getByTestId('files-open-path')).toContainText('beta.md');
    });

    test('Filter changed files leaves the filter input focused', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await page.getByTestId('thread-dock-toggle-files').click();
        await expect(page.getByTestId('changes-filter-hint')).toBeVisible();
        await openPalette(page);

        await palette(page).fill('filter changed');
        await page.keyboard.press('Enter');

        await expect(palette(page)).toHaveCount(0);
        await expect(page.getByLabel('Filter files')).toBeFocused();
    });

    test('Focus the composer leaves the composer focused', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        await openPalette(page);

        await palette(page).fill('focus the composer');
        await page.keyboard.press('Enter');

        await expect(palette(page)).toHaveCount(0);
        await expect(page.getByTestId('thread-composer-input')).toBeFocused();
    });
});

test.describe('sub-threads', () => {
    for (const { verb, query, path, title, accept } of [
        { verb: 'Drop', query: 'drop a sub', path: '/threads/builder1/stack/drop', title: 'Drop Builder?', accept: 'palette-confirm-accept' },
        { verb: 'Take over', query: 'take over', path: '/threads/builder1/stack/take-over', title: 'Take over Builder?', accept: 'palette-confirm-accept' },
    ]) {
        test(`${verb} a sub-thread picks it, asks first and acts after confirm`, async ({ yak, page }) => {
            await yak.open('thread/shell-stack');
            await expect(page.getByTestId('work-row-builder1')).toBeVisible();
            await openPalette(page);

            await palette(page).fill(query);
            await page.keyboard.press('Enter');
            await expect(action(page, `thread-stack-${verb === 'Drop' ? 'drop' : 'take-over'}-builder1`)).toBeVisible();
            await page.keyboard.press('Enter');
            await expect(page.getByTestId('palette-confirm')).toContainText(title);
            await page.getByTestId('palette-confirm-cancel').click();
            await expect(page.getByTestId('palette-confirm')).toHaveCount(0);
            expect(yak.sentTo('POST', path)).toEqual([]);

            await page.keyboard.press('Enter');
            await page.getByTestId(accept).click();

            await expect(palette(page)).toHaveCount(0);
            await yak.waitForSent('POST', path);
        });
    }

    test('Drop tells a person who comes too late who drives the sub-thread', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        yak.answer('POST', '/threads/builder1/stack/drop', () => {
            yak.props.errors = { drop: 'Priya drives this now, so the main thread no longer waits for it.' };
        });
        await openPalette(page);
        await palette(page).fill('drop a sub');
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');

        await page.getByTestId('palette-confirm-accept').click();

        await expect(page.getByText('Priya drives this now, so the main thread no longer waits for it.').first()).toBeVisible();
    });
});

test.describe('while a turn runs', () => {
    test('Stop the turn asks for confirmation and stops only after confirm', async ({ yak, page }) => {
        await yak.open('thread/working');
        await expect(page.getByTestId('thread-stop')).toBeVisible();
        await openPalette(page);

        await palette(page).fill('stop the turn');
        await page.keyboard.press('Enter');
        await expect(page.getByText('Stop the turn?')).toBeVisible();
        await expect(page.getByText('Yak stops work on this thread now. Changes made so far stay in the sandbox.')).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).click();

        await expect(page.getByTestId('confirm-dialog')).toHaveCount(0);
        await expect(palette(page)).toBeVisible();
        expect(yak.sentTo('POST', '/threads/thread01/stop')).toEqual([]);

        await page.keyboard.press('Enter');
        await page.getByTestId('palette-confirm-accept').click();

        await expect(palette(page)).toHaveCount(0);
        await yak.waitForSent('POST', '/threads/thread01/stop');
    });
});
