import { expect, test } from '../support/yak.ts';

test('the review tab groups the pull requests of the viewer by review state', async ({ yak, page }) => {
    await yak.open('repositories/index');

    await page.getByRole('button', { name: 'Threads' }).click();
    await page.getByTestId('thread-filter-review').click();

    await expect(page.getByTestId('review-group-back-to-you')).toContainText('Back to you thread');
    await expect(page.getByTestId('review-group-not-reviewed')).toContainText('Not reviewed thread');
    await expect(page.getByTestId('review-group-not-reviewed')).toContainText('Conflicts');
    await expect(page.getByTestId('review-group-with-yak')).toContainText('With Yak thread');
    await expect(page.getByTestId('review-group-approved')).toContainText('Approved by you');
    await expect(page.getByTestId('review-group-approved').getByTestId('thread-group-count')).toHaveText('1');
    await expect(page.getByTestId('review-group-back-to-you').getByTestId('thread-row-pr')).toContainText('#7');
    await expect(page.getByTestId('review-group-back-to-you').getByTestId('thread-row-pr')).toContainText('Ready');
    await expect(page.getByTestId('review-group-approved')).not.toContainText('Approved thread');

    await page.getByTestId('review-group-approved').locator('button[aria-expanded]').click();

    await expect(page.getByTestId('review-group-approved')).toContainText('Approved thread');
});

test('the review tab asks a viewer without a GitHub account to link one', async ({ yak, page }) => {
    await yak.open('repositories/index');
    yak.answers['/threads/list'].review.needsGitHubLink = true;

    await page.getByRole('button', { name: 'Threads' }).click();
    await page.getByTestId('thread-filter-review').click();

    await expect(page.getByTestId('review-link-github')).toBeVisible();
    await expect(page.getByTestId('review-link-github')).toHaveAttribute('href', '/settings/profile');
});
