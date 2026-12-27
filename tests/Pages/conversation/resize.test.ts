import type { Locator, Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

/* The line between the conversation and an open view. */
const preview = '/threads/thread01#panel=preview';
const handle = (page: Page) => page.getByTestId('conversation-resize-handle');
const width = async (box: Locator): Promise<number> => Math.round((await box.boundingBox())?.width ?? 0);
const conversation = (page: Page) => page.getByTestId('thread-conversation');
const stored = (page: Page) => page.evaluate(() => window.localStorage.getItem('yak:conversation-width'));
const isWide = (page: Page, pixels: number) => expect.poll(() => width(conversation(page))).toBe(pixels);

/** Takes the line at a place where no arrow lies on it, and moves it. */
async function grab(page: Page, by: number): Promise<void> {
    const box = await handle(page).boundingBox();
    const [x, y] = [(box?.x ?? 0) + (box?.width ?? 0) / 2, (box?.y ?? 0) + 60];
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + by / 2, y + 40);
    await page.mouse.move(x + by, y + 80);
}

async function drag(page: Page, by: number): Promise<void> {
    await grab(page, by);
    await page.mouse.up();
}

test.describe('the line between the conversation and the open view', () => {
    test.use({ viewport: { width: 1440, height: 900 } });
    test.beforeEach(({ page }) => page.emulateMedia({ reducedMotion: 'reduce' }));

    for (const [name, saved, address] of [['a thread', 'thread/shell-stack', '#panel=preview'], ['an idea', 'ideas/thread-with-page', '']] as const) {
        test(`${name} starts at 380 px, follows the line, and keeps the width after a reload`, async ({ yak, page }) => {
            const { url } = yak.serve(saved);
            await yak.open(saved, undefined, url + address);
            await isWide(page, 380);
            await expect(handle(page)).toHaveAttribute('aria-valuenow', '380');

            await grab(page, 120);
            // The page follows while the button is still down, without its slow movement.
            expect(await width(conversation(page))).toBe(500);
            expect(await conversation(page).evaluate((element) => getComputedStyle(element).transitionProperty)).toBe('none');
            expect(await stored(page)).toBeNull();
            await page.mouse.up();

            await expect(handle(page)).toHaveAttribute('aria-valuenow', '500');
            expect(await stored(page)).toBe('500');
            expect(await page.evaluate(() => window.getSelection()?.toString())).toBe('');

            await page.reload();
            await isWide(page, 500);
            await handle(page).dblclick({ position: { x: 5, y: 60 } });
            await isWide(page, 380);
            expect(await stored(page)).toBe('380');
        });
    }

    test('the conversation keeps 320 px and the view 400 px', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 380);

        await drag(page, -300);
        await isWide(page, 320);
        await expect(handle(page)).toHaveAttribute('aria-valuemin', '320');

        await drag(page, 1000);
        await expect.poll(() => width(page.getByTestId('thread-dock'))).toBe(400);
        await expect(handle(page)).toHaveAttribute('aria-valuenow', String(await handle(page).getAttribute('aria-valuemax')));
    });

    test('the arrow keys change the width', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', undefined, preview);
        const separator = page.getByRole('separator', { name: 'Width of the conversation' });
        await separator.focus();
        await page.keyboard.press('ArrowRight');
        await isWide(page, 396);
        await page.keyboard.press('ArrowLeft');
        await page.keyboard.press('ArrowLeft');
        await isWide(page, 364);
        expect(await stored(page)).toBe('364');
    });

    test('Escape puts the line back and leaves the view open', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 380);
        await grab(page, 150);
        await isWide(page, 530);
        await page.keyboard.press('Escape');
        await isWide(page, 380);

        await page.mouse.move(900, 300);
        await page.mouse.up();
        await isWide(page, 380);
        expect(await stored(page)).toBeNull();
        await expect(page.getByTestId('thread-dock')).toHaveAttribute('data-open', 'true');
    });

    test('a pointer that is lost puts the line back', async ({ yak, page }) => {
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 380);
        await grab(page, 150);
        await handle(page).dispatchEvent('pointercancel', { pointerId: 1 });
        await isWide(page, 380);
        await page.mouse.up();
        expect(await stored(page)).toBeNull();
    });

    test('a smaller window takes room from the conversation for that moment only', async ({ yak, page }) => {
        await page.addInitScript(() => window.localStorage.setItem('yak:conversation-width', '700'));
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 687);

        await page.setViewportSize({ width: 1000, height: 900 });
        await expect.poll(() => width(page.getByTestId('thread-dock'))).toBe(400);
        // A click on the line is no choice, and neither is a key that cannot make it wider.
        await handle(page).click({ position: { x: 5, y: 60 } });
        await page.keyboard.press('ArrowRight');
        expect(await stored(page)).toBe('700');

        await page.setViewportSize({ width: 1920, height: 900 });
        await isWide(page, 700);
    });

    test('at 900 px beside the thread list both give way, and nothing scrolls sideways', async ({ yak, page }) => {
        await page.setViewportSize({ width: 900, height: 700 });
        await yak.open('thread/shell-stack', undefined, preview);
        await page.getByTestId('show-threads').click();
        await isWide(page, 243);
        expect(await width(page.getByTestId('thread-dock'))).toBeGreaterThan(300);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(900);
    });

    test('hiding a wide conversation moves it out completely, and it comes back as wide', async ({ yak, page }) => {
        await page.addInitScript(() => window.localStorage.setItem('yak:conversation-width', '600'));
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 600);
        const right = async (): Promise<number> => Math.round(((await conversation(page).boundingBox())?.x ?? 0) + 600);
        const left = (await right()) - 600;

        await page.getByTestId('thread-dock-hide-thread').click();
        await expect.poll(right).toBe(left);
        await expect(handle(page)).toHaveCount(0);

        await page.getByTestId('thread-dock-show-thread').click();
        await expect.poll(right).toBe(left + 600);
        await expect(handle(page)).toBeVisible();
    });

    test('a stored width that makes no sense is ignored, and so is storage that is blocked', async ({ yak, page }) => {
        await page.addInitScript(() => window.localStorage.setItem('yak:conversation-width', '-5'));
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 380);

        await page.addInitScript(() => Object.defineProperty(window, 'localStorage', { get: () => { throw new Error('blocked'); } }));
        await page.reload();
        await isWide(page, 380);
        await drag(page, 60);
        await isWide(page, 440);
    });

    test('there is no line without a view, on a phone, or in the frame of a sub-thread', async ({ yak, page }) => {
        const { url } = await yak.open('thread/shell-stack');
        await expect(conversation(page)).toBeVisible();
        await expect(handle(page)).toHaveCount(0);

        await page.goto(`${url}?panel=1#panel=files`);
        await expect(page.getByTestId('thread-dock')).toHaveAttribute('data-open', 'true');
        await expect(handle(page)).toHaveCount(0);

        await page.setViewportSize({ width: 390, height: 800 });
        await page.goto(`${url}#panel=preview`);
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
        await expect(handle(page)).toHaveCount(0);
    });

    for (const pane of ['files', 'overview']) {
        test(`the window of the ${pane} pane has no line, and a stored width leaves it alone`, async ({ yak, page }) => {
            await page.addInitScript((name) => {
                window.name = `yak-pane:${name}`;
                window.localStorage.setItem('yak:conversation-width', '600');
            }, pane);
            await yak.open('thread/shell-stack', undefined, pane === 'overview' ? undefined : `/threads/thread01#panel=${pane}`);
            const shown = page.getByTestId(pane === 'overview' ? 'pane-window-overview' : 'thread-dock');
            await expect.poll(() => width(shown)).toBe(1440);
            await expect(conversation(page)).toBeHidden();
            await expect(handle(page)).toHaveCount(0);
        });
    }
});

test.describe('with a finger', () => {
    test.use({ viewport: { width: 1200, height: 800 }, hasTouch: true });

    test('the line follows a finger', async ({ yak, page, browserName }) => {
        test.skip(browserName !== 'chromium', 'Only Chromium sends real touches here.');
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await yak.open('thread/shell-stack', undefined, preview);
        await isWide(page, 380);
        const box = await handle(page).boundingBox();
        const [x, y] = [(box?.x ?? 0) + (box?.width ?? 0) / 2, (box?.y ?? 0) + 60];
        const touch = await page.context().newCDPSession(page);
        await touch.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
        await touch.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + 40, y: y + 10 }] });
        await touch.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + 80, y: y + 10 }] });
        await touch.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await isWide(page, 460);
        expect(await stored(page)).toBe('460');
    });
});
