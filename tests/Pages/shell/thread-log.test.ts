import { expect, test } from '../support/yak.ts';
import { modifierClicks, recordWindowOpen } from './helpers.ts';

test('lists threads from several sources and marks the log as the current page', async ({ yak, page }) => {
    await yak.open('threads/log');

    await expect(page.getByText('Thread log').first()).toBeVisible();
    await expect(page.getByTestId('thread-log-row-linear01')).toContainText('Linear thread');
    await expect(page.getByTestId('thread-log-row-linear01')).toContainText('Linear ENG-7');
    await expect(page.getByTestId('thread-log-row-sentry01')).toContainText('Sentry thread');
    await expect(page.getByTestId('thread-log-row-longname')).toContainText('A very long thread title');
    await expect(page.getByLabel('Operations').getByRole('link', { name: 'Thread log' })).toHaveAttribute('aria-current', 'page');
});

test('picking a source puts it in the address and asks the server for it', async ({ yak, page }) => {
    await yak.open('threads/log');

    await page.getByTestId('thread-log-view').click();
    await page.getByTestId('view-filter').click();
    await page.getByTestId('filter-source').click();
    await page.getByTestId('filter-source-sentry').click();

    const sent = await yak.waitForSent('GET', '/threads/log', 2);
    expect(sent.query).toMatchObject({ 'sources[]': 'sentry' });
    await expect.poll(() => decodeURIComponent(new URL(page.url()).search)).toContain('sources[]=sentry');
});

test('grouping by a second level saves both and puts a heading where each group starts', async ({ yak, page }) => {
    await yak.open('threads/log', (props) => {
        props.arrangement!.group = 'source';
    });
    yak.answer('PATCH', '/settings/lists/thread-log', ({ body }) => {
        yak.props.arrangement = body;
    });
    await expect(page.getByTestId('group-heading-0')).toHaveText(['Linear', 'Sentry', 'Dashboard']);

    await page.getByTestId('thread-log-view').click();
    await page.getByTestId('view-group').click();
    // The menu that led here stays beside its submenu.
    await expect(page.getByTestId('view-sort')).toBeVisible();
    await page.getByTestId('view-subgroup-day').click();

    expect((await yak.waitForSent('PATCH', '/settings/lists/thread-log')).body).toEqual({ group: 'source', subgroup: 'day', hidden: [] });
    await expect(page.getByTestId('group-heading-1')).toHaveText(['Today', 'Today', 'Today', 'Older']);
});

test('a hidden column leaves the table at once', async ({ yak, page }) => {
    await yak.open('threads/log');
    yak.answer('PATCH', '/settings/lists/thread-log', ({ body }) => {
        yak.props.arrangement = body;
    });
    await expect(page.getByRole('columnheader', { name: 'Cost' })).toBeVisible();

    await page.getByTestId('thread-log-view').click();
    await page.getByTestId('view-details').click();
    await page.getByTestId('view-detail-cost').click();

    await expect(page.getByTestId('thread-log-table').locator('th', { hasText: 'Cost' })).toHaveCount(0);
    expect((await yak.waitForSent('PATCH', '/settings/lists/thread-log')).body).toMatchObject({ hidden: ['cost'] });
});

test('shows an empty log and an empty filtered log', async ({ yak, page }) => {
    await yak.open('threads/log-empty');
    await expect(page.getByText('No threads yet.')).toBeVisible();

    await yak.open('threads/log-empty', (props) => {
        props.filters.search = 'nothing';
    });
    await expect(page.getByText('No threads match these filters.')).toBeVisible();
});

test('a row opens in a new tab on a modifier click and the log stays', async ({ yak, page }) => {
    await yak.open('threads/log');
    const opened = await recordWindowOpen(page);
    const cell = page.getByTestId('thread-log-row-linear01').locator('td').last();

    for (const { options } of modifierClicks) {
        await cell.click(options);
    }

    await expect.poll(opened).toEqual(['/threads/linear01', '/threads/linear01', '/threads/linear01']);
    expect(new URL(page.url()).pathname).toBe('/threads/log');
});

test('fits the table inside its container with a long title', async ({ yak, page }) => {
    await yak.open('threads/log');

    await expect(page.getByTestId('thread-log-table')).toBeVisible();
    await expect.poll(() => page.getByTestId('thread-log-scroll').evaluate((box) => box.scrollWidth <= box.clientWidth)).toBe(true);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('keeps the log out of the thread selection and out of the seen marks', async ({ yak, page }) => {
        await yak.open('threads/log');

        await expect(page.getByTestId('thread-log-row-linear01')).toBeVisible();
        await expect(page.getByTestId('mobile-tab-tasks')).not.toHaveAttribute('aria-current', 'page');
        await page.getByTestId('mobile-nav-trigger').click();
        await expect(page.getByTestId('mobile-nav').getByRole('link', { name: 'Thread log' })).toHaveAttribute('aria-current', 'page');
        expect(yak.sentTo('POST', '/threads/log/seen')).toEqual([]);
    });

    test('filters from the sheet', async ({ yak, page }) => {
        await yak.open('threads/log');

        await page.getByTestId('thread-log-view').click();
        const sheet = page.getByRole('dialog', { name: 'View' });
        await sheet.getByTestId('view-filter').click();
        await page.getByTestId('filter-source').click();
        await page.getByTestId('filter-source-sentry').click();
        // A submenu takes the sheet over, and Back returns to the one before it.
        await page.getByTestId('view-menu-back').click();
        await expect(page.getByTestId('filter-status')).toBeVisible();

        await expect.poll(() => decodeURIComponent(new URL(page.url()).search)).toContain('sources[]=sentry');
    });
});

test('offers a retry when loading more threads fails', async ({ yak, page }) => {
    const saved = await yak.open('threads/log');
    const rows = saved.props.rows;
    let isOffline = true;
    yak.answer('GET', '/threads/log', ({ query }) => {
        if (query.page !== '2') {
            return;
        }
        if (isOffline) {
            return { status: 500, json: { message: 'offline' } };
        }
        const more = { ...rows, current_page: 2, next_page_url: null, data: [{ ...rows.data[0], id: 'older001', title: 'An older thread' }] };

        return { json: { ...saved, props: { ...saved.props, rows: more }, scrollProps: { rows: { ...saved.scrollProps.rows, currentPage: 2, previousPage: 1, nextPage: null } }, url: '/threads/log?page=2' }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    });

    await page.getByTestId('thread-log-scroll').evaluate((box) => box.scrollTo(0, 100000));
    await expect(page.getByText('Could not load more threads.')).toBeVisible();

    isOffline = false;
    await page.getByTestId('thread-log-retry').click();

    await expect(page.getByTestId('thread-log-row-older001')).toBeVisible();
    await expect(page.getByText('Could not load more threads.')).toHaveCount(0);
});

// The second one saves what is already saved: the answer is page 1 again all the same.
for (const [change, submenu, choice] of [
    ['a hidden column', 'view-details', 'view-detail-cost'],
    ['the same group picked again', 'view-group', 'view-group-none'],
]) {
    test(`${change} after scrolling starts the scroll at page 2 again, so no rows go missing`, async ({ yak, page }) => {
        const saved = await yak.open('threads/log');
        const first = saved.props.rows;
        yak.answer('GET', '/threads/log', ({ query }) => {
            if (query.page === undefined) {
                return;
            }
            const next = Number(query.page);
            const rows = { ...first, current_page: next, data: [{ ...first.data[0], id: `onpage0${next}`, title: `On page ${next}` }] };

            return { json: { ...saved, props: { ...saved.props, rows }, scrollProps: { rows: { ...saved.scrollProps.rows, currentPage: next, previousPage: next - 1, nextPage: next + 1 } } }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
        });
        yak.answer('PATCH', '/settings/lists/thread-log', ({ body }) => {
            yak.props.arrangement = body;
        });
        const timesAskedForPage2 = () => yak.sentTo('GET', '/threads/log').filter(({ query }) => query.page === '2').length;
        const scrollDown = () => page.getByTestId('thread-log-scroll').evaluate((box) => box.scrollTo(0, 100000));
        await scrollDown();
        await expect(page.getByTestId('thread-log-row-onpage02')).toBeVisible();
        expect(timesAskedForPage2()).toBe(1);

        await page.getByTestId('thread-log-view').click();
        await page.getByTestId(submenu).click();
        await page.getByTestId(choice).click();
        await yak.waitForSent('PATCH', '/settings/lists/thread-log');

        // The save sent page 1 again, so the rows of page 2 have to come again too.
        await expect
            .poll(async () => {
                await scrollDown();

                return timesAskedForPage2();
            })
            .toBe(2);
        await expect(page.getByTestId('thread-log-row-onpage02')).toBeVisible();
    });
}

test('a thread that leaves its group and the pages on screen leaves the list with the next refresh', async ({ yak, page }) => {
    const statuses = { working: { key: 'working', label: 'Working', tone: 'info' }, done: { key: 'done', label: 'Done', tone: 'ok' } };
    const saved = await yak.open('threads/log', (props) => {
        props.arrangement!.group = 'status';
        props.rows.data.forEach((row: { status: object }, index: number) => (row.status = index < 2 ? statuses.working : statuses.done));
    });
    const [finished, working] = saved.props.rows.data;
    const headings = page.getByTestId('group-heading-0');
    await expect(headings).toHaveText(['Working', 'Done']);
    const asked = page.waitForRequest((request) => request.headers()['x-yak-loaded-pages'] !== undefined);

    // It finishes, and sorts among the done threads of a later page.
    saved.props.rows.data = saved.props.rows.data.slice(1);
    await page.clock.fastForward(16_000);

    expect((await asked).headers()).toMatchObject({ 'x-yak-loaded-pages': '1', 'x-inertia-reset': 'rows' });
    await expect(page.getByTestId(`thread-log-row-${finished.id}`)).toHaveCount(0);
    await expect(page.getByTestId(`thread-log-row-${working.id}`)).toBeVisible();
    await expect(headings).toHaveText(['Working', 'Done']);
});
