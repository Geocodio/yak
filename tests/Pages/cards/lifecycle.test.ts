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

    test('going somewhere else while the black hole plays stops it, and the close does not pull the person back', async ({ yak, page }) => {
        yak.serve('home/start');
        yak.serve('changelog');
        // The redirect home, if it came; a link prefetching the home page is not a visit.
        const visitsHome: string[] = [];
        page.on('request', (request) => {
            if (new URL(request.url()).pathname === '/' && request.headers().purpose !== 'prefetch') {
                visitsHome.push(request.url());
            }
        });
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'done', { result: { redirectTo: '/' } }) };
            props.flash = { ...props.flash, startedRunId: 21 };
        });

        await expect(page.getByTestId('thread-black-hole')).toBeAttached();
        await page.getByTestId('rail-changelog').click();

        await expect(page).toHaveURL('/changelog');
        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
        await expect(page.getByText('Thread closed.')).toBeVisible();
        await expect(page.getByTestId('app-content')).toHaveCSS('opacity', '1');
        expect(visitsHome).toEqual([]);
    });

    test('the server drops the closing thread from the list at once, and its row still stays to fade with the black hole', async ({ yak, page }) => {
        yak.serve('home/start');
        await yak.open('thread/cards/with-pull-request');
        const withoutThread = { ...yak.props.threadList, threads: [] };
        yak.answer('GET', '/threads/list', { json: withoutThread });
        // The close job is quick: by the time the page hears back, the thread is closed and gone from every list.
        yak.answer('POST', '/threads/thread01/close', () => {
            yak.props.threadList = withoutThread;
            yak.props.actionRuns = { 'thread.close': run('thread.close', 'done', { result: { redirectTo: '/' } }) };
            yak.props.flash = { ...yak.props.flash, startedRunId: 21 };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();

        await expect(page.getByTestId('thread-black-hole')).toBeAttached();
        await page.waitForFunction(() => {
            const row = document.querySelector<HTMLElement>('[data-testid="thread-row-thread01"]');

            return document.querySelector('[data-testid="thread-black-hole"]') !== null && row !== null && Number(getComputedStyle(row).opacity) === 0;
        });
        await expect(page).toHaveURL('/');
        await expect(page.getByTestId('thread-row-thread01')).toHaveCount(0);
    });

    test('the black hole opens the moment the close is confirmed, plays once, and leaves while the close still runs', async ({ yak, page }) => {
        yak.serve('home/start');
        await yak.open('thread/cards/with-pull-request');
        let answer = () => {};
        const answered = new Promise<void>((resolve) => {
            answer = resolve;
        });
        yak.answer('POST', '/threads/thread01/close', async () => {
            await answered;
            yak.props.actionRuns = { 'thread.close': run('thread.close', 'pending') };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();

        await expect(page.getByTestId('thread-black-hole')).toBeAttached();
        expect(yak.sentTo('POST', '/threads/thread01/close')).toHaveLength(1);
        answer();
        // The close is still pending: the page does not wait for it.
        await expect(page).toHaveURL('/');
        await expect(page.getByText('Thread closed.')).toBeVisible();
        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
        await expect(page.getByTestId('thread-row-thread01')).toHaveCount(0);
    });

    test('a close goes on to the next thread of the sidebar', async ({ yak, page }) => {
        const next = { title: 'Fix the billing export' };
        yak.serve('thread/live/other');
        await yak.open('thread/cards/with-pull-request', (props) => {
            const list = props.threadList!;
            list.threads = [...list.threads, { ...list.threads[0], id: 'thread02', ...next, isStarred: false }];
        });
        yak.answer('POST', '/threads/thread01/close', () => {
            yak.props.actionRuns = { 'thread.close': run('thread.close', 'pending') };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();

        await expect(page).toHaveURL('/threads/thread02');
        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
    });

    test('a close that fails gives the page back out of the black hole, with the reason', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request');
        yak.answer('POST', '/threads/thread01/close', () => {
            yak.props.actionRuns = { 'thread.close': run('thread.close', 'failed', { message: 'Yak could not close the thread. Try again in a moment.' }) };
            yak.props.flash = { ...yak.props.flash, startedRunId: 21 };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();

        await expect(page.getByTestId('job-failure')).toContainText('Could not close the thread');
        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
        await expect(page.getByTestId('app-content')).toHaveCSS('opacity', '1');
        await expect(page.getByTestId('job-failure')).toBeInViewport();
        expect(page.url()).toContain('/threads/thread01');
    });

    test('a close that fails after the page has fallen in still gives the page back', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request');
        let answer = () => {};
        const answered = new Promise<void>((resolve) => {
            answer = resolve;
        });
        yak.answer('POST', '/threads/thread01/close', async () => {
            await answered;

            return { status: 500, body: 'Server error' };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();
        await expect(page.getByTestId('app-content')).toHaveCSS('opacity', '0');
        answer();

        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
        await expect(page.getByTestId('app-content')).toHaveCSS('opacity', '1');
        expect(page.url()).toContain('/threads/thread01');
    });

    test('under reduced motion a quick close still goes on to the next thread of the sidebar', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        yak.serve('thread/live/other');
        await yak.open('thread/cards/with-pull-request', (props) => {
            const list = props.threadList!;
            list.threads = [...list.threads, { ...list.threads[0], id: 'thread02', title: 'Fix the billing export', isStarred: false }];
        });
        // The close is done by the time the page hears back, and the run says to go home.
        yak.answer('POST', '/threads/thread01/close', () => {
            yak.props.actionRuns = { 'thread.close': run('thread.close', 'done', { result: { redirectTo: '/' } }) };
            yak.props.flash = { ...yak.props.flash, startedRunId: 21 };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();

        await expect(page).toHaveURL('/threads/thread02');
        expect(yak.sentTo('GET', '/')).toHaveLength(0);
    });

    test('Back while the black hole plays stops it, and the page the person went back to shows', async ({ yak, page }) => {
        const thread = yak.serve('thread/cards/with-pull-request');
        await yak.open('changelog', (props) => {
            props.threadList = thread.props.threadList;
        });
        await page.getByTestId('thread-row-thread01').getByRole('link').first().click();
        await expect(page).toHaveURL('/threads/thread01');
        yak.answer('POST', '/threads/thread01/close', () => {
            yak.props.actionRuns = { 'thread.close': run('thread.close', 'pending') };
        });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();
        await page.getByTestId('thread-close-confirm').click();
        await expect(page.getByTestId('thread-black-hole')).toBeAttached();
        await page.goBack();

        await expect(page).toHaveURL('/changelog');
        await expect(page.getByTestId('thread-black-hole')).not.toBeAttached();
        await expect(page.getByTestId('app-content')).toHaveCSS('opacity', '1');
    });
});
