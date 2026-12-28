import { expect, test } from '../support/yak.ts';
import { boxOf, expectTouchTarget, isOnScreen, phone, shortPhone } from './helpers.ts';

test.describe('the cards and the composer on a phone', () => {
    test.use(phone);

    test('stacks the co-owner buttons at 44 px, in the order Approve, Request changes, Reject', async ({ yak, page }) => {
        await yak.open('thread/phone/co-owner');
        const buttons = page.getByTestId('card-co-owner').locator('[data-testid="co-owner-approve"], [data-testid="co-owner-request-changes"], [data-testid="co-owner-reject"]');
        await expect(buttons).toHaveCount(3);
        const boxes = await Promise.all((await buttons.all()).map(boxOf));

        for (const box of boxes) {
            expect(box.height).toBeGreaterThanOrEqual(43.5);
        }
        expect(boxes[1].y).toBeGreaterThan(boxes[0].y);
        expect(boxes[2].y).toBeGreaterThan(boxes[1].y);
        expect(boxes[0].width).toBeCloseTo(boxes[2].width, 0);
    });

    test('stacks the stop buttons at 44 px, and Retry asks the server to try again', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        const buttons = page.getByTestId('card-stop').locator('[data-testid="stop-retry"], [data-testid="stop-move"], [data-testid="stop-show-log"]');
        await expect(buttons).toHaveCount(3);
        const boxes = await Promise.all((await buttons.all()).map(boxOf));

        for (const box of boxes) {
            expect(box.height).toBeGreaterThanOrEqual(43.5);
        }
        expect(boxes[1].y).toBeGreaterThan(boxes[0].y);

        await page.getByTestId('stop-retry').click();
        await yak.waitForSent('POST', '/threads/thread02/retry');
    });

    test('draws the thread as the boards do: tabs, card in the scroller, a one-line composer, no tab bar', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        await expect(page.locator('[data-testid^="thread-phone-tab-"]:not([data-testid$="dot"])').first()).toHaveText('Chat');
        await expect(page.getByTestId('thread-phone-tab-overview')).toHaveText('Overview');
        await expect.poll(() => page.getByTestId('thread-conversation-scroller').evaluate((scroller) => scroller.contains(document.querySelector('[data-testid="card-stop"]')))).toBe(true);
        expect((await boxOf(page.getByTestId('thread-composer'))).height).toBeLessThan(110);
        await expect(page.getByTestId('thread-composer-tools-row')).toBeHidden();
        await expect(page.getByTestId('mobile-tab-bar')).toBeHidden();
        await expect(page.getByTestId('thread-phone-pill')).toHaveText('CI failed');
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

        await page.getByTestId('thread-composer-input').click();
        await expect(page.getByTestId('composer-model')).toBeVisible();
        await expect(page.getByTestId('thread-send')).toBeVisible();
    });

    test('reaches the composer tools from the keyboard: focusing the field reveals them, Send comes first in the tab order', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        const tools = page.getByTestId('thread-composer-tools-row');
        await expect(tools).toBeHidden();

        await page.getByTestId('thread-composer-input').focus();
        await expect(tools).toBeVisible();
        await expect.poll(() => tools.locator('button').count()).toBeGreaterThan(0);

        await page.getByTestId('thread-composer-input').fill('x');
        await page.keyboard.press('Tab');
        await expect(page.getByTestId('thread-send')).toBeFocused();

        const order = await page.evaluate(() => [...document.querySelectorAll('[data-testid="thread-composer-input"], [data-testid="thread-send"], [data-testid="thread-composer-tools"]')].map((node) => (node as HTMLElement).dataset.testid));
        expect(order).toEqual(['thread-composer-input', 'thread-send', 'thread-composer-tools']);
        expect((await boxOf(page.getByTestId('thread-send'))).y).toBeLessThan((await boxOf(page.getByTestId('thread-composer-tools'))).y);
    });

    test('gives every control a 44 px target, in the navigation too', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        await page.getByTestId('thread-composer-input').click();
        await expect(page.getByTestId('thread-composer-tools')).toBeVisible();

        await expectTouchTarget(page.locator('[data-testid^="thread-phone-tab-"]:not([data-testid$="dot"]):not([data-testid$="count"])'));
        await expectTouchTarget(page.locator('[data-testid="thread-composer-tools"] button:visible'));
        await expectTouchTarget(page.getByTestId('mobile-nav-toggle'));
        await expectTouchTarget(page.getByTestId('thread-send'));

        await page.getByTestId('mobile-nav-toggle').click();
        await expect(page.getByTestId('mobile-nav')).toBeVisible();
        const switcher = page.locator('[data-testid="mobile-section-switcher"] button');
        await expect(switcher).toHaveCount(4);
        for (const button of await switcher.all()) {
            expect((await boxOf(button)).height).toBeGreaterThanOrEqual(43.5);
        }
    });

    test('keeps the way out of a thread: the navigation drawer, in place of the tab bar', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        await expect(page.getByTestId('mobile-tab-bar')).toBeHidden();
        await page.getByTestId('mobile-nav-toggle').click();
        await expect(page.getByTestId('mobile-nav').getByRole('button', { name: 'New thread' })).toBeVisible();
        await expect(page.getByTestId('mobile-section-switcher')).toContainText('Operations');
        await expect(page.getByTestId('mobile-section-switcher')).toContainText('Settings');
        await page.getByTestId('mobile-section-operations').click();
        await expect(page.getByTestId('mobile-nav')).toContainText('PR reviews');
        await expect(page.getByTestId('mobile-nav').locator('nav')).toContainText('Repositories');
    });

    test('opens the drawer from the header toggle, closes it again, and finds the palette in it', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        await expect(page.getByTestId('mobile-nav')).toHaveCount(0);
        await page.getByTestId('mobile-nav-toggle').click();
        await expect(page.getByTestId('mobile-section-threads')).toHaveText(/Threads/);
        await expect(page.getByTestId('mobile-section-operations')).toHaveText(/Operations/);
        await expect(page.getByTestId('mobile-section-insights')).toHaveText(/Insights/);
        await expect(page.getByTestId('mobile-section-settings')).toHaveText(/Settings/);

        await page.getByTestId('mobile-nav').getByTestId('thread-search-button').click();
        await expect(page.getByTestId('app-palette')).toBeVisible();
        await page.keyboard.press('Escape');

        await page.getByTestId('mobile-nav-close').click();
        await expect(page.getByTestId('mobile-nav')).toHaveCount(0);
    });

    test('keeps what was typed in a card when the screen grows to a desktop and back, with the card inline in the conversation below 1024 px', async ({ yak, page }) => {
        await yak.open('thread/phone/co-owner');
        const isInScroller = () => page.getByTestId('thread-conversation-scroller').evaluate((scroller) => scroller.contains(document.querySelector('[data-testid="card-co-owner"]')));
        await page.setViewportSize({ width: 1280, height: 800 });
        await page.getByTestId('co-owner-request-changes').click();
        await page.getByTestId('co-owner-feedback-text').fill('Please also cover the proration.');
        await expect.poll(async () => !(await isInScroller())).toBe(true);

        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(isInScroller).toBe(true);
        await expect(page.getByTestId('co-owner-feedback-text')).toHaveValue('Please also cover the proration.');

        await page.setViewportSize({ width: 1280, height: 800 });
        await expect.poll(async () => !(await isInScroller())).toBe(true);
        await expect(page.getByTestId('co-owner-feedback-text')).toHaveValue('Please also cover the proration.');
    });
});

test.describe('on the short phone', () => {
    test.use(shortPhone);

    test('keeps the composer, and Send once the field is tapped, on the screen with a stop card above them, and no scroll of the page', async ({ yak, page }) => {
        await yak.open('thread/phone/stopped');
        await expect(page.getByTestId('card-stop')).toBeVisible();
        await page.getByTestId('thread-composer-input').click();
        await expect(page.getByTestId('thread-send')).toBeVisible();
        for (const testId of ['thread-composer', 'thread-composer-input', 'thread-send']) {
            await expect.poll(() => isOnScreen(page.getByTestId(testId)), { message: testId }).toBe(true);
        }
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight + 1)).toBe(true);
        await expect(page.getByTestId('stop-retry')).toBeVisible();
    });

    test('scrolls a card that grows into view when the reader is at the bottom, and offers the jump when they scrolled up', async ({ yak, page }) => {
        await yak.open('thread/phone/co-owner');
        await page.getByTestId('co-owner-request-changes').click();
        const field = page.getByTestId('co-owner-feedback-text');
        await expect(field).toBeVisible();
        await expect.poll(async () => {
            const scroller = await boxOf(page.getByTestId('thread-conversation-scroller'));
            const box = await boxOf(field);

            return box.y + box.height <= scroller.y + scroller.height + 1 && box.y >= scroller.y - 1;
        }).toBe(true);

        await yak.open('thread/phone/co-owner');
        await page.getByTestId('thread-conversation-scroller').evaluate((scroller) => {
            scroller.scrollTop = 0;
        });
        await page.getByTestId('co-owner-request-changes').dispatchEvent('click');
        await expect(page.getByTestId('thread-jump-to-newest')).toBeVisible();
    });

    test('keeps the submit button and the composer reachable with a keyboard-sized viewport over the question form', async ({ yak, page }) => {
        await page.setViewportSize({ width: 390, height: 400 });
        await yak.open('thread/phone/question');
        const submit = page.getByTestId('questions-submit');
        await submit.scrollIntoViewIfNeeded();
        await expect(submit).toBeVisible();
        const box = await boxOf(submit);
        const composer = await boxOf(page.getByTestId('thread-composer'));
        expect(box.y + box.height).toBeLessThanOrEqual(composer.y + 1);
        expect(composer.y + composer.height).toBeLessThanOrEqual(400 + 1);
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight + 1)).toBe(true);
        // The button is the topmost thing at its own centre: nothing floats over it.
        expect(await submit.evaluate((button) => {
            const rect = button.getBoundingClientRect();

            return button.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2));
        })).toBe(true);
    });

    test('keeps a queued message, the field and Send on rows of their own inside the composer', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        await expect(page.getByTestId('thread-queued-messages')).toBeVisible();
        await page.getByTestId('thread-composer-input').click();
        await expect(page.getByTestId('thread-send')).toBeVisible();
        for (const testId of ['thread-composer-input', 'thread-send']) {
            const box = await boxOf(page.getByTestId(testId));
            expect(box.x).toBeGreaterThanOrEqual(0);
            expect(box.x + box.width).toBeLessThanOrEqual(375);
        }
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });
});

test.describe('a wider screen', () => {
    test('lays the 768 px page out with tabs and the cards inline, and no tab bar', async ({ yak, page }) => {
        await page.setViewportSize({ width: 768, height: 1024 });
        await yak.open('thread/phone/stopped');
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
        await expect(page.getByTestId('mobile-tab-bar')).toBeHidden();
        await expect.poll(() => page.getByTestId('thread-conversation-scroller').evaluate((scroller) => scroller.contains(document.querySelector('[data-testid="card-stop"]')))).toBe(true);
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('puts the card above the composer instead of in the scroller', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await yak.open('thread/phone/co-owner');
        await expect(page.getByTestId('card-co-owner')).toBeVisible();
        expect(await page.getByTestId('thread-conversation-scroller').evaluate((scroller) => scroller.contains(document.querySelector('[data-testid="card-co-owner"]')))).toBe(false);
    });

    test('drops what was typed in a card when the reader leaves the thread, so it comes back clean', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        yak.serve('thread/phone/stopped');
        await yak.open('thread/phone/co-owner');
        await page.getByTestId('co-owner-request-changes').click();
        await page.getByTestId('co-owner-feedback-text').fill('Please also cover the proration.');

        await page.locator('a[href$="/threads/thread02"]').first().click();
        await expect(page.getByTestId('card-stop')).toBeVisible();
        await page.locator('a[href$="/threads/thread01"]').first().click();
        await expect(page.getByTestId('co-owner-request-changes')).toBeVisible();
        await expect(page.getByTestId('co-owner-feedback-text')).toHaveCount(0);
    });
});
