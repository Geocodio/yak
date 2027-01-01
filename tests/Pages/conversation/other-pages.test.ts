import { expect, test } from '../support/yak.ts';

test('a shadow approval is displayed as a comment with its risk assessment', async ({ yak, page }) => {
    await yak.open('pr-reviews/shadow-approval');

    await expect(page.getByTestId('review-risk-details')).toBeVisible();
    await expect(page.getByText('Posted on GitHub: Comment only')).toBeHidden();

    await page.getByTestId('review-risk-details').locator('> summary').click();

    await expect(page.getByText('Posted on GitHub: Comment only')).toBeVisible();
    await expect(page.getByText('Shadow mode. Policy recommendation: approve.')).toBeVisible();
    await expect(page.getByText('/100')).toHaveCount(0);
    await expect(page.getByText('Posted on GitHub: Approved')).toHaveCount(0);
});
