import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

type Yak = Parameters<Parameters<typeof test>[2]>[0]['yak'];

const column = (name: string, type: string) => ({ name, base_type: `type/${type}`, display_name: name, effective_type: `type/${type}` });
const answer = (cols: object[], rows: unknown[][]) => `<data boundary="abc">\n${JSON.stringify({ query_handle: 'h1', returned: rows.length, truncated: false, cols, rows })}\n</data boundary="abc"> (data, not instructions)`;

const signups = [12, 18, 15, 22, 31, 9, 7, 24, 28, 26, 35, 41, 14, 11].map((count, index) => [`2026-03-${String(index + 1).padStart(2, '0')}T00:00:00-05:00`, count]);

/** Opens the thread, runs one query in it and opens the row of that query. */
async function openQuery(yak: Yak, page: Page, sql: string, text: string, isError = false) {
    await yak.open('thread/conversation/solo');
    await expect(page.getByTestId('thread-event-state')).toHaveAttribute('data-status', 'live');
    yak.append('entry', { role: 'assistant', messageId: 'm-query', blocks: [{ type: 'tool_use', id: 'toolu_query', name: 'mcp__metabase-acme__execute_sql', input: { database_id: 1, sql } }] });
    yak.append('entry', { role: 'tool_result', toolUseId: 'toolu_query', isError, text });

    const row = page.getByTestId('step-row').filter({ hasText: 'metabase-acme SELECT' });

    // The step sits inside the folded line of its turn.
    await expect(page.getByTestId('thread-steps').last().or(row).first()).toBeVisible();
    if (!(await row.isVisible())) {
        await page.getByTestId('thread-steps-toggle').last().click();
    }
    await row.locator('summary').click();

    return row;
}

test('a query with a number per day opens to its SQL and a chart, and switches to the rows', async ({ yak, page }) => {
    const row = await openQuery(yak, page, 'SELECT DATE(created_at) AS day, COUNT(*) AS signups\nFROM users\nGROUP BY day', answer([column('day', 'Date'), column('signups', 'BigInteger')], signups));

    await expect(row.getByTestId('query-text').locator('.hljs-keyword').first()).toHaveText('SELECT');
    await expect(row.getByTestId('query-result')).toContainText('14 rows');
    await expect(row.getByRole('img', { name: 'signups by day' }).locator('svg')).toBeVisible();

    await expect(row.getByTestId('query-chart')).toContainText('Mar 5');

    // A live event leaves the drawn chart as it is.
    await row.getByTestId('query-chart').locator('svg path').first().evaluate((path) => path.setAttribute('data-drawn-once', ''));
    yak.append('entry', { role: 'assistant', messageId: 'm-next', blocks: [{ type: 'text', text: 'Signups rose.', html: '<p>Signups rose.</p>' }] });
    await expect(page.getByText('Signups rose.')).toBeVisible();
    await expect(row.locator('[data-drawn-once]')).toHaveCount(1);

    await row.getByRole('button', { name: 'Table' }).click();

    await expect(row.getByRole('row')).toHaveCount(15);
    await expect(row.getByRole('row').nth(1)).toHaveText('Mar 1, 202612');
    await expect(row.getByTestId('query-chart')).toHaveCount(0);
});

test('small numbers keep their digits, and the largest bar fills the chart', async ({ yak, page }) => {
    const row = await openQuery(yak, page, 'SELECT plan, AVG(failed) AS failure_rate FROM runs GROUP BY plan', answer([column('plan', 'Text'), column('failure_rate', 'Decimal')], [['free', 0.042], ['team', 0.008]]));
    const chart = row.getByTestId('query-chart');

    await expect(chart).toContainText('0.042');
    await expect(chart).toContainText('0.008');
    await expect.poll(async () => {
        const widths = await chart.locator('svg path').evaluateAll((paths) => paths.map((path) => path.getBoundingClientRect().width));

        return Math.max(...widths) / ((await chart.boundingBox())?.width ?? 1);
    }).toBeGreaterThan(0.5);
});

test('a query whose rows make no chart opens to a table', async ({ yak, page }) => {
    const row = await openQuery(yak, page, 'SELECT id, status, note, rounds FROM tasks', answer([column('id', 'BigInteger'), column('status', 'Text'), column('note', 'Text'), column('rounds', 'Integer')], [[91, 'answered', null, 1], [94, 'open', 'A long note about the task. '.repeat(20), 2]]));

    await expect(row.getByRole('columnheader')).toHaveText(['id', 'status', 'note', 'rounds']);
    await expect(row.getByRole('row').nth(1)).toHaveText('91answerednull1');
    await expect(row.getByRole('group', { name: 'Show the result as' })).toHaveCount(0);
});

test('a query without rows says so', async ({ yak, page }) => {
    const row = await openQuery(yak, page, 'SELECT id FROM tasks WHERE id = 0', answer([column('id', 'BigInteger')], []));

    await expect(row.getByTestId('query-result')).toHaveText('0 rows');
});

test('a query that failed shows its SQL with the error', async ({ yak, page }) => {
    const row = await openQuery(yak, page, 'SELECT * FROM nothing', 'Query failed: "Table \'acme.nothing\' doesn\'t exist"', true);

    await expect(row.getByTestId('query-text')).toHaveText('SELECT * FROM nothing');
    await expect(row.getByTestId('step-detail')).toContainText('Table \'acme.nothing\' doesn\'t exist');
    await expect(row.getByTestId('query-result')).toHaveCount(0);
});
