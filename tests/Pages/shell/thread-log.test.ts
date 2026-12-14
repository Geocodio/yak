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

    await page.getByTestId('filter-source').click();
    await page.getByTestId('filter-source-sentry').click();

    const sent = await yak.waitForSent('GET', '/threads/log', 2);
    expect(sent.query).toMatchObject({ 'sources[]': 'sentry' });
    await expect.poll(() => decodeURIComponent(new URL(page.url()).search)).toContain('sources[]=sentry');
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

        await page.getByTestId('open-filters').click();
        await page.getByTestId('thread-log-filters-sheet').getByTestId('filter-source').click();
        await page.getByTestId('filter-source-sentry').click();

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
