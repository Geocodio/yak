import { expect, test } from '../support/yak.ts';

const run = (kind: string, status: 'pending' | 'done' | 'failed', extra: Record<string, unknown> = {}) => ({
    id: 21,
    kind,
    status,
    message: null,
    result: null,
    startedAt: '2026-03-02T09:30:01+00:00',
    finishedAt: status === 'pending' ? null : '2026-03-02T09:30:04+00:00',
    ...extra,
});

test.describe('closing and deleting a thread', () => {
    test('shows Closing while the job runs, and a failure with Retry', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'pending') };
        });
        await expect(page.getByTestId('thread-closing')).toContainText('Closing');

        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'failed', { message: 'Yak could not close the thread. Try again in a moment.' }) };
        });
        await expect(page.getByTestId('job-failure')).toContainText('Could not close the thread');
        await expect(page.getByTestId('job-failure').getByRole('button', { name: 'Retry' })).toBeVisible();
    });

    test('shows Deleting while the job runs, and a failure with Retry', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.delete.thread01': run('thread.delete.thread01', 'pending') };
        });
        await expect(page.getByTestId('thread-deleting')).toContainText('Deleting');

        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.delete.thread01': run('thread.delete.thread01', 'failed', { message: 'The sandbox could not be destroyed yet. Try again in a moment.' }) };
        });
        await expect(page.getByTestId('job-failure')).toContainText('Could not delete the thread');
        await expect(page.getByTestId('job-failure')).toContainText('The sandbox could not be destroyed yet.');
    });

    test('a close from the thread page swallows the page into a black hole, then goes home', async ({ yak, page }) => {
        yak.serve('home/start');
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'done', { result: { redirectTo: '/' } }) };
            props.flash = { ...props.flash, startedRunId: 21 };
        });

        await expect(page.getByTestId('thread-black-hole')).toBeAttached();
        // The thread's row in the sidebar fades and folds away while the black hole is still on screen.
        await page.waitForFunction(() => {
            const row = document.querySelector<HTMLElement>('[data-testid="thread-row-thread01"]');

            return document.querySelector('[data-testid="thread-black-hole"]') !== null && row !== null && Number(getComputedStyle(row).opacity) === 0;
        });
        await expect(page).toHaveURL('/');
        await expect(page.getByTestId('thread-row-thread01')).toHaveCount(0);
        await expect(page.getByTestId('welcome-page')).toBeVisible();
        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
        await expect(page.getByTestId('app-content')).toBeVisible();
    });

    test('under reduced motion a close goes home without the black hole', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        yak.serve('home/start');
        await page.addInitScript(() => {
            new MutationObserver(() => {
                if (document.querySelector('[data-testid="thread-black-hole"]') !== null) {
                    (window as unknown as { sawBlackHole: boolean }).sawBlackHole = true;
                }
            }).observe(document, { childList: true, subtree: true });
        });
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'done', { result: { redirectTo: '/' } }) };
            props.flash = { ...props.flash, startedRunId: 21 };
        });

        await expect(page.getByTestId('welcome-page')).toBeVisible();
        expect(await page.evaluate(() => (window as unknown as { sawBlackHole?: boolean }).sawBlackHole === true)).toBe(false);
    });
});
