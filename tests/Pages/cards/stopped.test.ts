import { expect, test } from '../support/yak.ts';

test.describe('the stop card', () => {
    test('says why Yak stopped, and Retry starts it again', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');
        const card = page.getByTestId('card-stop');

        await expect(card).toContainText('Yak could not finish this change');
        await expect(page.getByTestId('stop-summary')).toHaveText('CI failed twice on the same test.');
        await expect(page.getByTestId('stop-next-step')).toHaveText('Press Retry and Yak will try again.');
        await expect(page.getByTestId('thread-composer').locator('textarea')).toHaveAttribute('placeholder', 'Write a note for Yak…');

        yak.answer('POST', '/threads/thread01/retry', () => {
            yak.props.card = null;
            yak.props.stopped = null;
            yak.props.composer.state = 'working';
        });
        await page.getByTestId('stop-retry').click();

        await yak.waitForSent('POST', '/threads/thread01/retry');
        await expect(card).toBeHidden();
    });

    test('moves to another repository from the stop card and from the header menu', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');

        await page.getByTestId('stop-move').click();
        await expect(page.getByText('Move to another repository').first()).toBeVisible();
        await page.getByTestId('move-target').click();
        await expect(page.getByText('Move this task to acme/site?')).toBeVisible();
        await page.getByTestId('move-confirm').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/move')).body).toMatchObject({ repo: 'acme/site' });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-move').click();
        await expect(page.getByTestId('move-target')).toHaveText('acme/site');
    });

    test('shows an expired co-owner request with no Retry button', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped', (props) => {
            props.isExpiredCoOwnerStop = true;
            props.stopped = { ...props.stopped!, summary: 'Nobody decided within 7 days, so Yak did not open the pull request.', nextStep: 'Send a message to continue this work.' };
            props.actions.canRetry = false;
        });

        await expect(page.getByTestId('card-stop')).toContainText('The co-owner request expired');
        await expect(page.getByTestId('stop-summary')).toContainText('Nobody decided within 7 days, so Yak did not open the pull request.');
        await expect(page.getByTestId('stop-next-step')).toHaveText('Send a message to continue this work.');
        await expect(page.getByTestId('stop-retry')).toHaveCount(0);
    });

    test('shows who stopped Yak', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('action', { kind: 'turn.stopped', actor: { id: 2, name: 'Priya Shah', firstName: 'Priya', initials: 'PS', avatarUrl: null, colour: 1 }, forPerson: null, text: null });

        await expect(page.getByTestId('thread-action')).toContainText('Priya stopped Yak');
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

        test('scrolls the progress row so the failed step is in view', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped');
            await expect(page.getByTestId('thread-progress-row')).toBeVisible();

            await expect(page.getByTestId('thread-progress-row').locator('[data-focus="true"]')).toBeInViewport({ ratio: 1 });
            expect(await page.evaluate(() => document.documentElement.scrollLeft)).toBe(0);
        });
    });
});
