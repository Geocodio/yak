import { expect, test } from '../support/yak.ts';
import { closed, openAt, openFullLog, overlay, serveLog } from './logHelpers.ts';

const runLine = (page: import('playwright/test').Page) => page.getByTestId('transcript-run-line');
const entryCount = (yak: import('../support/yak.ts').Yak) => yak.sentTo('GET', /^\/threads\/thread01\/runs\/\d+\/log$/).length;

test.describe('the full log of finished runs', () => {
    test.beforeEach(({ yak }) => {
        serveLog(yak);
    });

    test('opens on the step of the address, moves between runs without closing and keeps the address in step', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(4));

        await expect(overlay(page)).toBeVisible();
        await expect(runLine(page)).toContainText('Run 1 of 2');
        await expect(runLine(page)).toContainText('59 steps');
        await expect(runLine(page)).toContainText('14m');
        await expect(page.getByTestId('run-previous')).toBeDisabled();
        await expect(page.getByTestId('run-next')).toBeEnabled();
        await expect(page.getByTestId('transcript-step')).toContainText('Step 2');

        await page.getByTestId('run-next').click();

        await expect(runLine(page)).toContainText('Run 2 of 2');
        await expect(overlay(page)).toContainText('echo three');
        await expect(page.getByTestId('run-next')).toBeDisabled();
        await expect.poll(() => new URL(page.url()).searchParams.get('log')).toBe('120');

        await page.getByTestId('run-previous').click();

        await expect(runLine(page)).toContainText('Run 1 of 2');
        await expect(page.getByTestId('run-previous')).toBeDisabled();
    });

    test('opens the run named by the page on its first step', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(120, '2'));

        await expect(runLine(page)).toContainText('Run 2 of 2');
        await expect(overlay(page)).toContainText('echo three');
    });

    test('searches a run, finds a step on a page that is not loaded yet, and restores the list when cleared', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(2));
        await expect(page.getByTestId('transcript-load-more')).toBeVisible();

        await page.getByTestId('transcript-search').fill('needle');

        await expect(page.getByTestId('transcript-search-count')).toHaveText('1 step matches');
        await expect(overlay(page)).toContainText('echo late');
        await expect(page.getByTestId('transcript-load-more')).toHaveCount(0);

        await page.getByTestId('transcript-search').fill('no such text anywhere');

        await expect(page.getByTestId('transcript-no-match')).toContainText('No steps match');

        await page.getByTestId('transcript-search-clear').click();

        await expect(page.getByTestId('transcript-load-more')).toBeVisible();
        await expect(page.getByTestId('transcript-search-count')).toHaveCount(0);
        await expect(overlay(page)).toContainText('echo step-4');
    });

    test('clears the search with Escape, closes with the next Escape and gives the focus back to the button that opened it', async ({ yak, page }) => {
        await yak.open('thread/changes/log', closed);
        await openFullLog(page);

        await page.keyboard.press('/');
        await page.keyboard.type('echo three');
        await expect(page.getByTestId('transcript-search-count')).toHaveText('1 step matches');

        await page.keyboard.press('Escape');
        await expect(overlay(page)).toBeVisible();
        await expect(page.getByTestId('transcript-search')).toHaveValue('');

        await page.keyboard.press('Escape');
        await expect(overlay(page)).toHaveCount(0);
        await expect(page.getByTestId('run-log-button').last()).toBeFocused();
    });

    test('steps with the arrow keys, closes with Escape, and keeps the overlay as wide on every step', async ({ yak, page }) => {
        await yak.open('thread/changes/log', closed);
        await openFullLog(page);
        await expect(overlay(page)).toContainText('Step 1 · Run');
        const widthOnFirst = await overlay(page).evaluate((element) => (element as HTMLElement).offsetWidth);

        await page.keyboard.press('ArrowRight');

        await expect(overlay(page)).toContainText('Step 2 · Reply');
        expect(await overlay(page).evaluate((element) => (element as HTMLElement).offsetWidth)).toBe(widthOnFirst);
        await page.keyboard.press('Escape');
        await expect(overlay(page)).toHaveCount(0);
    });

    test('shows a failed step, a step with no output yet and a long output, with Previous step in reach', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(2));

        await expect(page.getByTestId('step-status')).toHaveText('Failed');
        await expect(overlay(page)).toContainText('Tests: 1 failed');
        await page.getByTestId('log-next').click();
        await expect(page.getByTestId('step-status')).toHaveText('No output yet');
        await page.getByTestId('log-next').click();
        await expect(page.getByTestId('step-status')).toHaveText('Done');
        await expect(overlay(page)).toContainText('line 1 of a long output');

        const isInView = await page.evaluate(() => {
            const button = document.querySelector('[data-testid="log-prev"]')!.getBoundingClientRect();
            const box = document.querySelector('[data-testid="transcript-overlay"]')!.getBoundingClientRect();

            return button.bottom <= box.bottom && button.top >= box.top;
        });
        expect(isInView).toBe(true);
    });

    test('shows shell commands with a prompt and tells a screen reader which step is open', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(2));

        await expect(overlay(page)).toContainText('$ vendor/bin/pest');
        await expect(page.getByTestId('transcript-step-announcement')).toContainText('Step 1, Run');
        await page.getByTestId('log-next').click();
        await expect(page.getByTestId('transcript-step-announcement')).toContainText('Step 2, Run');
    });

    test('shows full replies, errors and the start of a session', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(120, '2'));

        await page.getByTestId('log-next').click();
        await expect(overlay(page)).toContainText('Step 2 · Reply');
        await expect(overlay(page)).toContainText('Approve with suggestions');
        await page.getByTestId('log-next').click();
        await expect(overlay(page)).toContainText('Step 3 · Error');
        await expect(overlay(page)).toContainText('Structured review missing required key: verdict');
        await page.getByTestId('log-next').click();
        await expect(overlay(page)).toContainText('Step 4 · Start');
        await expect(overlay(page)).toContainText('Session started');
    });

    test('goes to the first result with Next step when a search has dropped the open step', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(2));
        await expect(page.getByTestId('transcript-step')).toContainText('Step 1');

        await page.getByTestId('transcript-search').fill('echo step-26');
        await expect(page.getByTestId('transcript-search-count')).toHaveText('1 step matches');
        await expect(page.getByTestId('log-next')).toBeEnabled();
        await page.getByTestId('log-next').click();

        await expect(page.getByTestId('transcript-step')).toContainText('Step 26');
    });

    test('starts the other run without the search, with the search box empty', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(120, '2'));

        await page.getByTestId('transcript-search').fill('echo three');
        await expect(page.getByTestId('transcript-search-count')).toHaveText('1 step matches');
        await page.getByTestId('run-previous').click();

        await expect(runLine(page)).toContainText('Run 1 of 2');
        await expect(overlay(page)).toContainText('vendor/bin/pest');
        await expect(page.getByTestId('transcript-search-count')).toHaveCount(0);
        await expect(page.getByTestId('transcript-search')).toHaveValue('');
    });

    test('scrolls the rail to the opened step, also when it is on a later page of the log', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(115));

        await expect(overlay(page)).toContainText('Step 58');
        await expect(page.locator('[data-log-selected]')).toBeVisible();
        await expect.poll(() => page.evaluate(() => {
            const row = document.querySelector('[data-log-selected]')!;
            const scroller = row.closest('[data-scroller]')!.getBoundingClientRect();
            const box = row.getBoundingClientRect();

            return box.top >= scroller.top - 1 && box.bottom <= scroller.bottom + 1;
        })).toBe(true);
        expect(entryCount(yak)).toBeGreaterThanOrEqual(2);
    });

    test('does not read the log again when stepping back to a step already seen', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(2));
        await expect(overlay(page)).toContainText('Step 1');
        await page.getByTestId('log-next').click();
        await expect(page.getByTestId('step-status')).toHaveText('No output yet');
        const before = entryCount(yak);

        await page.getByTestId('log-prev').click();

        await expect(page.getByTestId('step-status')).toHaveText('Failed');
        expect(entryCount(yak)).toBe(before);
    });

    test('keeps Next step enabled on the last loaded step while there are more pages, and asks for the next page', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(99));
        await expect(page.getByTestId('transcript-step')).toContainText('Step 50');
        await expect(page.getByTestId('log-next')).toBeEnabled();

        await page.getByTestId('log-next').click();

        await expect(page.getByTestId('transcript-step')).toContainText('Step 51');
        expect(yak.sentTo('GET', /^\/threads\/thread01\/runs\/1\/log$/).some((sent) => sent.query.cursor === '99')).toBe(true);
    });

    test('wraps a long command inside the detail pane', async ({ yak, page }) => {
        await yak.open('thread/changes/log', openAt(2));
        yak.answers['/threads/thread01/runs/1/log'].entries[0].input = 'docker run --rm -v /workspace:/var/www '.repeat(20);
        await page.reload();

        await expect(overlay(page)).toContainText('docker run --rm');
        const overflows = await page.evaluate(() => {
            const box = document.querySelector('[data-testid="transcript-overlay"]')!;

            return [...box.querySelectorAll('pre')].some((pre) => pre.getBoundingClientRect().right > box.getBoundingClientRect().right);
        });
        expect(overflows).toBe(false);
    });
});

test('disables Previous step and Next step on a run with one step', async ({ yak, page }) => {
    serveLog(yak, { onRequest: (sent) => ({ json: { entries: yak.answers[sent.path].entries.slice(0, 1), nextCursor: null } }) });
    await yak.open('thread/changes/log', closed);

    await openFullLog(page);

    await expect(overlay(page)).toContainText('echo three');
    await expect(page.getByTestId('log-prev')).toBeDisabled();
    await expect(page.getByTestId('log-next')).toBeDisabled();
});

test('keeps the open step in the address, and takes it out on close, when a refresh that started before answers late', async ({ yak, page }) => {
    serveLog(yak);
    await yak.open('thread/changes/log', openAt(4), '/threads/thread01?run=2#panel=files');
    await expect(page.getByTestId('run-next')).toBeEnabled();
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

    /** Holds the answer to the page's next refresh until it is let go. */
    const holdRefresh = async () => {
        let answer!: () => void;
        const gate = new Promise<void>((resolve) => (answer = resolve));
        const before = yak.sentTo('GET', '/threads/thread01').length;
        yak.answer('GET', '/threads/thread01', async () => void (await gate));
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: `refresh-${before}` });
        await yak.waitForSent('GET', '/threads/thread01', before + 1);

        return async () => {
            const answered = page.waitForResponse((response) => new URL(response.url()).pathname === '/threads/thread01');
            answer();
            await answered;
        };
    };
    const stepInAddress = () => new URL(page.url()).searchParams.get('log');
    const panelInAddress = () => new URL(page.url()).hash;

    const answerFirst = await holdRefresh();
    await page.getByTestId('run-next').click();
    await expect.poll(stepInAddress).toBe('120');
    expect(panelInAddress()).toBe('#panel=files');
    yak.props.thread.title = 'Renamed by the first refresh';
    await answerFirst();
    await expect(page.getByTestId('thread-title')).toContainText('Renamed by the first refresh');
    await expect.poll(stepInAddress).toBe('120');

    const answerSecond = await holdRefresh();
    await page.keyboard.press('Escape');
    await expect(overlay(page)).toHaveCount(0);
    yak.props.thread.title = 'Renamed by the second refresh';
    await answerSecond();
    await expect(page.getByTestId('thread-title')).toContainText('Renamed by the second refresh');
    await expect.poll(stepInAddress).toBeNull();
    expect(panelInAddress()).toBe('#panel=files');
});

test('keeps Next step disabled until the log has loaded', async ({ yak, page }) => {
    let open!: () => void;
    const gate = new Promise<void>((resolve) => (open = resolve));
    serveLog(yak, { onRequest: async () => void (await gate) });
    await yak.open('thread/changes/log', closed);

    await openFullLog(page);

    await expect(page.getByTestId('log-next')).toBeDisabled();
    await expect(page.getByTestId('log-prev')).toBeDisabled();
    open();
    await expect(page.getByTestId('log-next')).toBeEnabled();
});

test('says so when searches come too fast and recovers on Retry', async ({ yak, page }) => {
    let isLimited = true;
    serveLog(yak, { onRequest: (sent) => (isLimited && sent.query.search !== undefined ? { status: 429, json: {} } : undefined) });
    await yak.open('thread/changes/log', openAt(2));

    await page.getByTestId('transcript-search').fill('late');
    await expect(page.getByTestId('transcript-error')).toContainText('Searching too fast, try again.');
    isLimited = false;
    await page.getByTestId('transcript-retry').click();

    await expect(page.getByTestId('transcript-search-count')).toHaveText('1 step matches');
});

test.describe('a run that is still going', () => {
    test.beforeEach(({ yak }) => {
        serveLog(yak);
    });

    test('opens the full log from the working row', async ({ yak, page }) => {
        await yak.open('thread/changes/log-running', closed);
        await page.getByTestId('thread-steps-toggle').click();

        await expect(page.getByTestId('run-log-button-running')).toBeVisible();
        await expect(page.getByTestId('run-log-button')).toHaveCount(0);
        await page.getByTestId('run-log-button-running').click();

        await expect(overlay(page)).toContainText('bin/deploy.sh');
    });

    test('shows the output of a step once it arrives, on the step that stays selected', async ({ yak, page }) => {
        await yak.open('thread/changes/log-running', openAt(2));
        await expect(overlay(page)).toContainText('Step 1 · Run');
        await expect(overlay(page)).not.toContainText('deploy finished successfully');

        yak.answers['/threads/thread01/runs/1/log'].entries[0].output = 'deploy finished successfully';
        await page.clock.fastForward(8000);

        await expect(overlay(page)).toContainText('deploy finished successfully');
        await expect(overlay(page)).toContainText('Step 1 · Run');
    });

    test('does not poll a searched log, and polls again once the search is cleared', async ({ yak, page }) => {
        await yak.open('thread/changes/log-running', openAt(2));
        await expect(overlay(page)).toContainText('Step 1 · Run');

        await page.getByTestId('transcript-search').fill('status');
        await expect(page.getByTestId('transcript-search-count')).toHaveText('1 step matches');
        const searched = entryCount(yak);
        await page.clock.fastForward(20_000);
        expect(entryCount(yak)).toBe(searched);

        await page.getByTestId('transcript-search-clear').click();
        await expect(page.getByTestId('transcript-search-count')).toHaveCount(0);
        const cleared = entryCount(yak);
        await page.clock.fastForward(20_000);

        await expect.poll(() => entryCount(yak)).toBeGreaterThan(cleared);
    });
});

test('does not read a finished run again when a step has no output', async ({ yak, page }) => {
    serveLog(yak);
    await yak.open('thread/changes/log', openAt(4));
    await expect(page.getByTestId('step-status')).toHaveText('No output yet');
    const before = entryCount(yak);

    await page.clock.fastForward(20_000);

    expect(before).toBeGreaterThan(0);
    expect(entryCount(yak)).toBe(before);
});
