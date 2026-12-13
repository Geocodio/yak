import { expect, test } from '../support/yak.ts';

test('shows the title, the video, the length and the pull request link of a walkthrough', async ({ yak, page }) => {
    await yak.open('walkthroughs/show');

    await expect(page.getByRole('heading', { name: 'Add the coverage map to the repository page' })).toBeVisible();
    await expect(page.getByTestId('walkthrough-video')).toBeVisible();
    await expect(page.getByTestId('walkthrough-pr-link')).toHaveAttribute('href', 'https://github.com/acme/app/pull/7');
    await expect(page.getByText('1:28')).toBeVisible();
});
