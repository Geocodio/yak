import type { Page } from 'playwright/test';
import { openEmbedThread, runInApp } from '../embed/helpers.ts';
import { expect, test } from '../support/yak.ts';

const steps = (page: Page) => page.getByTestId('thread-steps');
const toggle = (page: Page) => page.getByTestId('thread-steps-toggle');

test.describe('a reader who comes to a thread', () => {
    test('sees a first visit in full', async ({ yak, page }) => {
        await yak.open('thread/conversation/folded', (props) => {
            props.lastReadSequence = null;
        });

        await expect(page.getByText('Read the file in chunks of 5,000 rows.').first()).toBeVisible();
        await expect(page.getByText('First I read the code of turn 1.')).toBeVisible();
        await expect(steps(page)).toHaveCount(0);
        await expect(page.getByTestId('thread-folded-reply')).toHaveCount(0);
        await expect(page.getByTestId('thread-reply-more')).toHaveCount(0);
    });

    test('sees what came after the last visit open, and the folds before it', async ({ yak, page }) => {
        await yak.open('thread/conversation/folded-unread');

        await expect(page.locator('#thread-unread-line')).toBeAttached();
        await expect(steps(page)).toHaveCount(2);
        await expect(page.getByTestId('thread-folded-reply')).toHaveCount(2);
        await expect(page.getByText('The test covers a file of 310 MB.')).toBeVisible();
        await expect(page.getByText('fills the memory of the job').first()).toBeVisible();
        // Everything that is folded sits before the line of the last visit.
        const isBeforeLine = await page.evaluate(() => {
            const line = document.getElementById('thread-unread-line') as HTMLElement;

            return [...document.querySelectorAll('[data-testid="thread-steps"], [data-testid="thread-folded-reply"]')].every((fold) => Boolean(fold.compareDocumentPosition(line) & Node.DOCUMENT_POSITION_FOLLOWING));
        });
        expect(isBeforeLine).toBe(true);
    });
});

test.describe('a reader who has read the thread', () => {
    test('finds the steps and the older reply folded, and opens a reply with More', async ({ yak, page }) => {
        await yak.open('thread/conversation/folded');

        await expect(steps(page)).toHaveCount(2);
        await expect(steps(page).first()).toContainText('Ran 3 commands, read 3 files');
        await expect(steps(page).first()).toContainText('6 steps');
        await expect(page.getByText('First I read the code')).toHaveCount(0);
        await expect(page.getByTestId('thread-folded-reply')).toHaveCount(1);
        await expect(page.getByTestId('thread-folded-reply')).toContainText('The import ran out of memory on the largest file.');
        await expect(page.getByTestId('thread-claude-message')).toContainText('Read the file in chunks of 5,000 rows.');
        await expect(page.getByText('fills the memory of the job')).toHaveCount(0);

        await page.getByTestId('thread-reply-more').click();

        await expect(page.getByText('fills the memory of the job').first()).toBeVisible();
        await expect(page.getByTestId('thread-reply-more')).toContainText('Show less');
    });

    test('opens the steps and the short words of a turn, and folds them again', async ({ yak, page }) => {
        await yak.open('thread/conversation/folded');

        await expect(toggle(page).first()).toHaveAttribute('aria-expanded', 'false');
        await toggle(page).first().click();

        await expect(toggle(page).first()).toHaveAttribute('aria-expanded', 'true');
        await expect(page.getByTestId('thread-steps-words')).toContainText('First I read the code of turn');
        await expect(page.getByTestId('thread-steps-body').getByTestId('step-row')).toHaveCount(6);
        await expect(page.getByTestId('thread-steps-body').getByTestId('run-log-button')).toBeVisible();

        await toggle(page).first().click();

        await expect(page.getByTestId('thread-steps-body')).toHaveCount(0);
    });

    for (const [name, selector] of [
        ['the steps of a turn', '[data-testid="thread-steps-toggle"]'],
        ['the newest reply', '[data-testid="thread-reply-more"]'],
        ['an older reply', '[data-testid="thread-folded-reply"] button'],
    ]) {
        test(`keeps ${name} where it is on the screen when it opens or folds`, async ({ yak, page }) => {
            await page.setViewportSize({ width: 1200, height: 560 });
            await yak.open('thread/conversation/folded');
            const first = page.locator(selector).first();
            await first.scrollIntoViewIfNeeded();
            const found = first.locator('xpath=ancestor::*[starts-with(@id,"message-") or @data-testid="thread-steps"][1]');
            const id = await found.getAttribute('id');
            // The message keeps its id while its fold button is swapped for the one that closes it.
            const box = id === null ? found : page.locator(`[id="${id}"]`);
            const button = box.locator('button').first();
            const top = async () => Math.round((await box.boundingBox())!.y);
            const before = await top();

            for (let click = 0; click < 2; click++) {
                await button.click();
                // The page reads its new height when it is drawn. Its own observers are older, so they have run when this one does.
                await page.evaluate(() => new Promise<void>((resolve) => new ResizeObserver(() => resolve()).observe(document.body)));
                // Let the follow of new content resume, as a reader would see it.
                await page.clock.fastForward(1500);
                expect(await top()).toBe(before);
            }
        });
    }

    test('opens the folded message that a link names', async ({ yak, page }) => {
        await yak.open('thread/conversation/folded', undefined, '/threads/thread01#message-reply1:0');

        await expect(page.getByTestId('thread-reply-fold')).toBeVisible();
        await expect(page.getByTestId('thread-folded-reply')).toHaveCount(0);
        await expect(steps(page)).toHaveCount(2);
    });

    test('opens the steps when a link names a short word of the turn', async ({ yak, page }) => {
        await yak.open('thread/conversation/folded', undefined, '/threads/thread01#message-lead1:0');

        await expect(page.getByTestId('thread-steps-words')).toContainText('First I read the code of turn 1.');
    });
});

test('shows what went to and came from the sub-threads as lines', async ({ yak, page }) => {
    await yak.open('thread/conversation/stack-lines');
    const lines = page.getByTestId('stack-message');

    await expect(lines).toHaveCount(2);
    await expect(lines.nth(0)).toContainText('Started 2 sub-threads: Website and Docs');
    await expect(lines.nth(1)).toContainText('Website asks: Which page replaces it?');

    await page.getByTestId('stack-message-toggle').first().click();

    await expect(lines.nth(0)).toContainText('Add the upload limits.');
});

test.describe('in the web view of the app', () => {
    test.use({ viewport: { width: 390, height: 360 } });

    test.beforeEach(async ({ page }) => runInApp(page));

    test('folds and asks, and only the conversation scrolls', async ({ yak, page }) => {
        await openEmbedThread(yak, 'folded-with-question');
        yak.answer('DELETE', '/threads/thread01/open-questions', () => {
            yak.props.openQuestions = [];
        });

        await expect(steps(page)).toHaveCount(2);
        await expect(page.getByTestId('thread-folded-reply')).toHaveCount(1);
        await expect(page.getByTestId('open-question')).toBeVisible();

        const scrolls = await page.evaluate(() => {
            const scroller = document.querySelector('[data-testid="thread-conversation-scroller"]') as HTMLElement;

            return {
                documentFitsWidth: document.documentElement.scrollWidth <= window.innerWidth,
                documentFitsHeight: document.documentElement.scrollHeight <= window.innerHeight,
                conversationScrolls: scroller.scrollHeight > scroller.clientHeight,
            };
        });
        expect(scrolls).toEqual({ documentFitsWidth: true, documentFitsHeight: true, conversationScrolls: true });

        await page.getByTestId('open-question-dismiss').click();

        await yak.waitForSent('DELETE', '/threads/thread01/open-questions');
        await expect(page.getByTestId('open-question')).toHaveCount(0);
    });
});

test('the live line stays the last row of a running turn, below the newest words', async ({ yak, page }) => {
    await yak.open('thread/phone/running');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    const live = page.locator('[data-testid="thread-steps"][data-live="true"]');
    await expect(live).toHaveCount(1);

    yak.append('entry', { role: 'assistant', messageId: 'note1', blocks: [{ type: 'text', text: 'Next I run the tests.', html: '<p>Next I run the tests.</p>' }] });
    const note = page.getByText('Next I run the tests.');
    await expect(note).toBeVisible();

    await expect(live).toHaveCount(1);
    expect(await note.evaluate((element, line) => Boolean(element.compareDocumentPosition(line as Node) & Node.DOCUMENT_POSITION_FOLLOWING), await live.elementHandle())).toBe(true);
    await expect(live.getByTestId('thread-steps-toggle')).toHaveClass(/bg-accent-soft/);
});
