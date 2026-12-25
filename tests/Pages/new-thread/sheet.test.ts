import { expect, savedPage, test } from '../support/yak.ts';
import { boxOf, phone } from '../phone/helpers.ts';

/** The saved start screen holds the data that the new-thread dialog asks for. */
function dialogData(props: Record<string, unknown>): void {
    const { repos, picker, defaultRepo, lastPicks } = savedPage('home/start').props;
    props.newThread = { repos, picker, defaultRepo, lastPicks };
}

test.describe('new thread on a phone', () => {
    test.use(phone);

    test('opens as a bottom sheet with a close button and a wide Start at its bottom', async ({ yak, page }) => {
        await yak.open('thread/phone/running', dialogData);
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread')));
        const sheet = page.getByTestId('new-thread-dialog');
        await expect(sheet).toBeVisible();
        await expect(sheet.getByTestId('start-thread-description')).toBeFocused();

        // The sheet slides up; it rests on the bottom edge of the screen.
        await expect.poll(async () => { const { y, height } = await boxOf(sheet); return Math.round(y + height); }).toBe(844);
        const [box, start] = [await boxOf(sheet), await boxOf(sheet.getByTestId('start-thread-submit'))];
        expect(box.width).toBe(390);
        expect(start.width).toBeGreaterThan(330);
        expect(box.y + box.height - (start.y + start.height)).toBeLessThan(40);

        await sheet.getByTestId('new-thread-close').click();
        await expect(sheet).toBeHidden();
    });
});

test('on a desktop, New thread works again after another page opened before its form had loaded', async ({ yak, page }) => {
    yak.serve('shell/repositories');
    await yak.open('home/start');
    yak.answer('GET', '/', () => new Promise(() => {}));
    await page.keyboard.press('Meta+Shift+o');
    await yak.waitForSent('GET', '/');
    await page.getByTestId('rail-operations').click();
    await page.getByTestId('sidebar').locator('a[href="/repos"]').click();
    await expect(page).toHaveURL(/\/repos$/);

    dialogData(yak.props);
    await page.keyboard.press('Meta+Shift+o');
    await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toBeVisible();
});

test('a desktop says when the form did not load, and Retry loads it', async ({ yak, page }) => {
    await yak.open('home/start');
    yak.answer('GET', '/', { status: 500, body: 'Server Error' });
    await page.keyboard.press('Meta+Shift+o');
    const dialog = page.getByTestId('new-thread-dialog');
    await expect(dialog).toContainText('Could not load the form');

    yak.answer('GET', '/', () => dialogData(yak.props));
    await dialog.getByRole('button', { name: 'Retry' }).click();
    await expect(dialog.getByTestId('start-thread-description')).toBeVisible();
});

test('New thread opens also when the answer carries the errors of an earlier form', async ({ yak, page }) => {
    await yak.open('home/start');
    yak.answer('GET', '/', () => {
        dialogData(yak.props);
        yak.props.errors = { name: 'The name is taken.' };
    });
    await page.keyboard.press('Meta+Shift+o');

    await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toBeVisible();
});

test('new thread stays a centred dialog on a desktop', async ({ yak, page }) => {
    await yak.open('home/start', dialogData);
    await page.keyboard.press('Meta+Shift+o');
    const dialog = page.getByTestId('new-thread-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('new-thread-close')).toHaveCount(0);
    const box = await boxOf(dialog);
    expect(box.width).toBeLessThanOrEqual(660);
});

test.describe('on an unfolded iPhone Duo on its side', () => {
    test.use({ viewport: { width: 951, height: 669 }, isMobile: true, hasTouch: true });

    test('the dialog moves above the on-screen keyboard, and back when it closes', async ({ yak, page }) => {
        await yak.open('home/start', dialogData);
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:open-new-thread')));
        const dialog = page.getByTestId('new-thread-dialog');
        await expect(dialog.getByTestId('start-thread-description')).toBeFocused();
        const middle = async () => { const { y, height } = await boxOf(dialog); return Math.round(y + height / 2); };
        await expect.poll(middle).toBeCloseTo(334.5, -1);

        // The browser of the test has no keyboard, so the visible part of the page gets shorter by hand.
        const showKeyboard = (height: number) => page.evaluate((height) => {
            Object.defineProperty(window.visualViewport, 'height', { configurable: true, get: () => window.innerHeight - height });
            window.visualViewport?.dispatchEvent(new Event('resize'));
        }, height);
        await showKeyboard(300);
        await expect.poll(async () => { const { y, height } = await boxOf(dialog); return y >= 0 && y + height <= 369; }).toBe(true);
        await expect.poll(middle).toBeCloseTo(184.5, -1);

        // With little room the dialog scrolls, so its last row stays in reach.
        await showKeyboard(450);
        await expect.poll(async () => { const { y, height } = await boxOf(dialog); return y >= 0 && y + height <= 219; }).toBe(true);
        expect(await dialog.evaluate((element) => { element.scrollTop = element.scrollHeight; return element.scrollTop > 0; })).toBe(true);

        // iOS moves the page up to a field low in the dialog: here so far that the page ends at the keyboard.
        const move = (offset: number) => page.evaluate((offset) => {
            Object.defineProperty(window.visualViewport, 'offsetTop', { configurable: true, get: () => offset });
            window.visualViewport?.dispatchEvent(new Event('scroll'));
        }, offset);
        await showKeyboard(300);
        await move(300);
        await expect.poll(async () => { const { y, height } = await boxOf(dialog); return y >= 300 && y + height <= 669; }).toBe(true);
        await expect.poll(middle).toBeCloseTo(484.5, -1);

        await move(0);
        await showKeyboard(0);
        await expect.poll(middle).toBeCloseTo(334.5, -1);
    });
});
