import { expect, test } from '../support/yak.ts';

test('a filter hides the repositories that do not fit, and one click brings them back', async ({ yak, page }) => {
    const { props } = await yak.open('repositories/index', (changed) => {
        changed.repositories.forEach((repo: { prReviewEnabled: boolean }, index: number) => (repo.prReviewEnabled = index === 0));
    });
    const [reviewed, other] = props.repositories.map((repo: { slug: string }) => page.getByTestId(`repo-row-${repo.slug}`));

    await page.getByTestId('repositories-view').click();
    await page.getByTestId('view-filter').click();
    await page.getByTestId('filter-review').click();
    await expect(page.getByTestId('filter-review-Yak checks on-count')).toHaveText('1');
    await page.getByTestId('filter-review-Yak checks on').click();

    await expect(other).toHaveCount(0);
    await expect(reviewed).toBeVisible();

    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page.getByTestId('repositories-view-filters').click();

    await expect(other).toBeVisible();
});
