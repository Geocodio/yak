import { expect, test } from '../support/yak.ts';

test('a shadow approval is displayed as a comment with its risk assessment', async ({ yak, page }) => {
    await yak.open('pr-reviews/shadow-approval');

    await expect(page.getByTestId('review-risk-details')).toBeVisible();
    await expect(page.getByText('GitHub review: Comment only')).toBeHidden();

    await page.getByTestId('review-risk-details').locator('> summary').click();

    await expect(page.getByText('GitHub review: Comment only')).toBeVisible();
    await expect(page.getByText('Shadow mode. Policy recommendation: approve.')).toBeVisible();
    await expect(page.getByText('/100')).toHaveCount(0);
    await expect(page.getByText('GitHub review: Approved')).toHaveCount(0);
});

test('the repo picker distinguishes an unreachable GitHub from no matches', async ({ yak, page }) => {
    await yak.open('repositories/create');
    yak.answer('GET', '/repos/github-search', { json: { repos: [], error: 'The GitHub App is not connected yet. Check the GitHub check on the health page.' } });

    await page.getByTestId('github-repo-search').fill('widgets');
    await page.clock.fastForward(400);

    await expect(page.getByText('The GitHub App is not connected yet')).toBeVisible();
    await expect(page.getByText('No repositories match')).toHaveCount(0);
});
