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
