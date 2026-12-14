import { expect, test } from '../support/yak.ts';

const failedLog = '/repos/acme/site/runs/fa11ed01/log';

test('lists the runs and shows the error of the failed setup with its full log', async ({ yak, page }) => {
    await yak.open('repositories/runs/failed');
    yak.answers[failedLog].entries = [{ id: 1, badge: 'info', text: 'Starting the app', at: '9:30:00 AM', kind: 'level', error: false, milestone: true, details: [] }];

    for (const id of ['fa11ed01', 'rsrch001', 'r3adyk01']) {
        await expect(page.getByTestId(`run-row-${id}`)).toBeVisible();
    }
    await expect(page.getByTestId('run-error')).toHaveText('port 8000 never answered within 90 seconds');

    await page.getByTestId('run-full-log').click();

    await expect(page.getByTestId('transcript-overlay')).toBeVisible();
    await expect(page.getByTestId('transcript-overlay').getByText('Starting the app')).toBeVisible();
    await expect(page.getByTestId('run-previous')).toHaveCount(0);
    await expect(page.getByTestId('run-next')).toHaveCount(0);
    await expect(page.getByText('Search this run')).toBeVisible();
});

test('retries a failed setup run with a post to its retry address', async ({ yak, page }) => {
    await yak.open('repositories/runs/failed');

    await page.getByTestId('run-retry').click();

    await yak.waitForSent('POST', '/repos/acme/site/runs/fa11ed01/retry');
});

test('keeps the open run in the address and the actions in the header', async ({ yak, page }) => {
    await yak.open('repositories/runs/failed', undefined, '/repos/acme/site/runs');

    await expect(page.getByTestId('run-setup-again')).toBeVisible();
    await expect(page.getByTestId('research-again')).toBeVisible();
    await expect(page.locator('[data-testid="run-list"] table')).toBeVisible();
    await expect(page).toHaveURL(/\/repos\/acme\/site\/runs\/fa11ed01$/);
    await expect(page.getByTestId('settings-main').getByTestId('run-setup-again')).toHaveCount(0);
});

test('links a research run to its thread and the concerns, and a ready setup to what Yak remembers', async ({ yak, page }) => {
    yak.serve('repositories/runs/ready');
    await yak.open('repositories/runs/research');

    await expect(page.getByTestId('run-open-thread')).toBeVisible();
    await expect(page.getByTestId('run-concerns')).toBeVisible();

    await page.getByTestId('run-row-r3adyk01').click();

    await expect(page.getByText('The dev environment is set up.')).toBeVisible();
    await expect(page.getByText('What Yak remembers for this repository')).toBeVisible();
    await expect(page.getByTestId('run-remembered')).toContainText('make test');
});

test('keeps the scroll of the list when a lower row is clicked outside the run cell', async ({ yak, page }) => {
    await yak.open('repositories/runs/failed', (props) => {
        const template = props.runs[2];
        for (let index = 1; index <= 30; index++) {
            props.runs.push({ ...template, id: `bulk${String(index).padStart(4, '0')}`, url: `/repos/acme/site/runs/bulk${String(index).padStart(4, '0')}` });
        }
        props.totalCount = props.runs.length;
    });
    yak.answer('GET', /^\/repos\/acme\/site\/runs\/bulk\d+$/, (sent) => {
        const id = sent.path.split('/').at(-1);
        yak.props.selected = { ...yak.props.selected, id, status: 'done', error: null, canRetry: false };
        yak.props.isRunOpen = true;
        yak.props.selectedUrl = sent.path;

        return { json: { component: 'Repositories/Runs', url: sent.path, version: null, props: yak.props }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    });
    const region = page.locator('[scroll-region]');
    const scrollDown = () => region.evaluate((element) => {
        element.scrollTop = 400;

        return element.scrollTop;
    });
    // The list can be scrolled only once its rows are laid out.
    await expect.poll(scrollDown).toBeGreaterThan(0);
    const before = await scrollDown();

    // A script click leaves the scroll position alone; a real click would first scroll the row into view.
    await page.locator('[data-testid="run-row-bulk0030"] td:nth-child(4)').evaluate((cell) => (cell as HTMLElement).click());

    await expect(page.getByTestId('run-detail')).toHaveAttribute('data-run-id', 'bulk0030');
    expect(await region.evaluate((element) => element.scrollTop)).toBe(before);
});

test('keeps the result line of a row in its column and shows it in full as a title', async ({ yak, page }) => {
    const long = 'port 8000 never answered within 90 seconds. '.repeat(6).trim();
    await yak.open('repositories/runs/failed', (props) => {
        props.runs[0].resultLine = long;
    });

    const line = page.getByTestId('run-row-fa11ed01').locator('span.truncate');
    await expect(line).toHaveAttribute('title', long);
    await expect.poll(() => line.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
    const column = await page.getByTestId('run-row-fa11ed01').locator('td').nth(1).boundingBox();
    const box = await line.boundingBox();
    expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual((column?.x ?? 0) + (column?.width ?? 0) + 1);
});

test('streams the steps of a running setup and opens one in the full log', async ({ yak, page }) => {
    await yak.open('repositories/runs/running');
    const log = page.getByTestId('run-live-log');
    await expect(log).toContainText('Installing composer packages');

    yak.answers['/repos/acme/site/runs/r3nn1ng1/log'].entries.push({ id: 3, badge: 'info', text: 'Starting the dev server', at: '9:32:00 AM', kind: 'level', error: false, milestone: true, details: [] });
    await page.clock.fastForward(8000);
    await expect(log).toContainText('Starting the dev server');

    await log.getByText('Starting the dev server').click();

    await expect(page.getByTestId('log-entry-open')).toBeVisible();
});

test('sends the kind in the address, and choosing All kinds again sends no such key', async ({ yak, page }) => {
    await yak.open('repositories/runs/failed');
    const lastQuery = () => yak.sentTo('GET', /^\/repos\/acme\/site\/runs/).at(-1)?.query;

    await page.getByTestId('run-filter-kind').selectOption('review');
    await expect.poll(lastQuery).toMatchObject({ kind: 'review' });

    await page.getByTestId('run-filter-kind').selectOption('');

    await expect.poll(() => lastQuery() !== undefined && !('kind' in lastQuery()!)).toBe(true);
});
