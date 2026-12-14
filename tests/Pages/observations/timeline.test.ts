import { expect, test } from '../support/yak.ts';

const timeline = 'observations/timeline';

test.describe('the observations timeline', () => {
    test('says what happened and why, and folds what repeats', async ({ yak, page }) => {
        await yak.open(timeline);
        const rows = page.getByTestId('observation-row');

        await expect(page.getByTestId('observation-day')).toHaveCount(2);
        await expect(rows).toHaveCount(7);
        const audit = rows.filter({ hasText: 'Security audit is still failing' });
        await expect(audit.getByTestId('observation-repeats')).toHaveText('3 times');
        await expect(audit).toContainText('Already on it. Earlier work already covers this job.');
        await expect(audit.getByTestId('observation-thread-state')).toHaveText('Waiting for an answer');
        await expect(rows.filter({ hasText: 'Daily limit reached' }).getByTestId('observation-repeats')).toHaveText('and 1 more');
    });

    test('opens one entry at a time with the checks, the facts and the thread', async ({ yak, page }) => {
        await yak.open(timeline);
        const cart = page.getByTestId('observation-row').filter({ hasText: 'TypeError' });

        await cart.getByRole('button').first().click();

        await expect(cart.getByTestId('observation-checks').getByRole('listitem')).toHaveText(['Fixable in code', 'Linked to a repository', 'New issue', 'Opened a thread']);
        await expect(cart.getByTestId('observation-thread-steps')).toContainText('Ready for review');
        await expect(cart.getByRole('link', { name: 'Review the pull request' })).toHaveAttribute('href', 'https://github.com/acme/site/pull/88');
        await expect(cart.getByTestId('observation-open-thread')).toHaveAttribute('href', /threads\/review01/);

        const previews = page.getByTestId('observation-row').filter({ hasText: 'Daily limit reached' });
        await previews.getByRole('button').first().click();
        await expect(previews.getByTestId('observation-details')).toContainText('The preview of feature/new-header failed');
        await expect(previews.getByTestId('observation-details')).toContainText('Missing script');
        await expect(page.getByTestId('observation-details')).toHaveCount(1);
    });

    test('filters from the summary and takes the filter away again', async ({ yak, page }) => {
        await yak.open(timeline);
        yak.answer('GET', '/observations', ({ query }) => {
            yak.props.filters.reason = query.reason ?? '';
        });
        const reason = page.getByTestId('observation-week').getByRole('button', { name: 'Already on it' });

        await reason.click();
        await expect(page).toHaveURL(/reason=already-on-it/);
        await expect(reason).toHaveAttribute('aria-pressed', 'true');

        await reason.click();
        await expect(page).toHaveURL(/\/observations$/);
        await expect(reason).toHaveAttribute('aria-pressed', 'false');
    });

    test('says so when nothing matches, and offers the way back', async ({ yak, page }) => {
        await yak.open(timeline, (props) => {
            props.observations.data = [];
            props.filters.repo = 'acme/app';
        });

        await expect(page.getByTestId('observations-empty')).toContainText('Nothing matches these filters');
        await page.getByRole('button', { name: 'Clear filters' }).click();
        await expect(page).toHaveURL(/\/observations$/);
    });
});
