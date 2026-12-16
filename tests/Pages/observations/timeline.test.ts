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

    test('nests the follow-ups under the row that opened the thread, and opens the rest in place', async ({ yak, page }) => {
        await yak.open(timeline);
        const audit = page.getByTestId('observation-row').filter({ hasText: 'Security audit failed on main' });
        const followUps = audit.getByTestId('observation-follow-up');

        await expect(followUps).toHaveCount(2);
        await expect(followUps.first()).toContainText('Already on it.');
        await expect(followUps.first().getByRole('link', { name: 'GitHub job' })).toHaveAttribute('href', 'https://github.com/acme/app/actions/runs/1/job/10');

        await audit.getByRole('button', { name: 'Show 1 more follow-up' }).click();
        await expect(followUps).toHaveCount(3);
        await expect(audit.getByRole('button', { name: /more follow-up/ })).toHaveCount(0);
    });

    test('marks the source in the circle: filled where Yak opened a thread, dashed where it did not', async ({ yak, page }) => {
        await yak.open(timeline);
        const rows = page.getByTestId('observation-row');
        const opened = rows.filter({ hasText: 'TypeError' }).getByTestId('observation-mark');
        const declined = rows.filter({ hasText: 'Daily limit reached' }).getByTestId('observation-mark');

        await expect(opened).toHaveClass(/bg-brand-sentry/);
        await expect(declined).toHaveClass(/border-dashed/);
        await expect(declined.locator('svg')).toBeVisible();
    });

    test('links the source without nesting a link in the button, and still opens on a click elsewhere', async ({ yak, page }) => {
        await yak.open(timeline);
        const cart = page.getByTestId('observation-row').filter({ hasText: 'TypeError' });
        const link = cart.getByRole('link', { name: 'Sentry issue' }).first();

        await expect(link).toHaveAttribute('href', 'https://sentry.example.com/issues/8123');
        await expect(link).toHaveAttribute('rel', 'noopener noreferrer');
        await expect(cart.locator('button a')).toHaveCount(0);

        const box = await cart.getByTestId('observation-mark').boundingBox();
        await page.mouse.click((box?.x ?? 0) + (box?.width ?? 0) / 2, (box?.y ?? 0) + (box?.height ?? 0) / 2);
        await expect(cart.getByTestId('observation-details')).toBeVisible();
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
