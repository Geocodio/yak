import { expect, test } from '../support/yak.ts';

const titles = (page: import('playwright/test').Page) => page.locator('[data-testid^="review-row-"]');

test('opens on what waits for you, four rows of a long group at first', async ({ yak, page }) => {
    await yak.open('reviews/list');

    await expect(page.getByTestId('rail-reviews-badge')).toHaveText('7');
    const asked = page.getByTestId('review-section-asked');
    await expect(asked.locator('li')).toHaveCount(4);
    await expect(asked).toContainText('2 new commits since your review');
    await expect(asked).toContainText('1 comment not sent');
    await asked.getByTestId('review-show-more').click();
    await expect(asked.locator('li')).toHaveCount(7);

    const own = page.getByTestId('review-section-self');
    await expect(own.locator('h3')).toHaveText([/New commits since your self-review/, /Ask a reviewer/, /Ready to merge/, /To self-review/]);
    await expect(own).toContainText('Approved by Noor');
    await expect(page.getByTestId('review-row-plants-web-41')).toHaveAttribute('href', '/reviews/plants-web/41');
});

test('picks a view, filters it with the keyboard and takes the filter off', async ({ yak, page }) => {
    await yak.open('reviews/list');

    await page.getByTestId('reviews-view').click();
    await expect(page.getByTestId('review-view-for-me-count')).toHaveText('11');
    await page.getByTestId('review-view-all').click();
    await expect(page.getByTestId('reviews-view')).toContainText('All open');

    await page.getByTestId('reviews-view').focus();
    await page.keyboard.press('Enter');
    await page.getByTestId('filter-state').focus();
    await page.keyboard.press('ArrowRight');
    await page.getByTestId('filter-state-draft').focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');

    await expect(titles(page)).toHaveCount(2);
    await page.getByTestId('reviews-view-filters').click();
    await expect(titles(page)).not.toHaveCount(2);
});

test('a view starts from its own grouping and filters', async ({ yak, page }) => {
    await yak.open('reviews/list');

    await page.getByTestId('reviews-view').click();
    await page.getByTestId('view-group').click();
    await page.getByTestId('view-group-repo').click();
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('review-section-asked')).toHaveCount(0);
    await page.getByTestId('reviews-view').click();
    await page.getByTestId('review-view-for-me').click();

    await expect(page.getByTestId('review-section-asked')).toBeVisible();
});

test('saves a view with what it shows', async ({ yak, page }) => {
    await yak.open('reviews/list');
    yak.answer('POST', '/reviews/views', () => {
        yak.props.savedViews = [{ id: 'view01', name: 'Everything', view: 'all', filters: {}, group: 'repo', order: 'oldest' }];
    });

    await page.getByTestId('reviews-view').click();
    await page.getByTestId('review-view-all').click();
    await page.getByTestId('reviews-view').click();
    await page.getByTestId('review-save-view').click();
    await page.getByTestId('review-view-name').fill('Everything');
    await page.getByTestId('review-view-save').click();

    expect((await yak.waitForSent('POST', '/reviews/views')).body).toMatchObject({ name: 'Everything', view: 'all' });
    await expect(page.getByTestId('reviews-view')).toContainText('Everything');
});

test('leads from an empty list to the pull requests that nobody has', async ({ yak, page }) => {
    await yak.open('reviews/nothing-waits');

    await expect(page.getByTestId('review-empty')).toContainText('1 open pull request has nobody assigned.');
    await page.getByTestId('review-show-nobody').click();
    await expect(titles(page)).toHaveCount(1);
});

for (const [name, text] of [
    ['loading', 'Loading pull requests'],
    ['unreachable', 'GitHub did not answer'],
    ['not-connected', 'Connect GitHub to start'],
]) {
    test(`says that the list is ${name}`, async ({ yak, page }) => {
        await yak.open(`reviews/${name}`);

        await expect(name === 'loading' ? page.getByRole('status', { name: text }) : page.getByRole('heading', { name: text })).toBeVisible();
    });
}

test('on a phone, Reviews in the bar opens the list with its number, and the menu is a sheet', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('reviews/list');

    await expect(page.getByTestId('mobile-tab-reviews')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('mobile-tab-reviews-badge')).toContainText('7');
    await page.getByTestId('reviews-view').click();
    await expect(page.getByTestId('reviews-view-menu')).toContainText('Save as a new view');
});

test('a row opens its review, and every way back leads to the same view', async ({ yak, page }) => {
    const address = '/reviews/acme/plants-web/41';
    await yak.open('reviews/list', (props) => {
        props.reviewList.rows.find((row: { number: number }) => row.number === 41).href = address;
    });
    yak.serve('review-page/change', (props) => {
        props.reviewCount = 7;
    });

    await page.getByTestId('reviews-view').click();
    await page.getByTestId('review-view-all').click();
    await page.getByTestId('reviews-view').click();
    await page.getByTestId('view-group').click();
    await page.getByTestId('view-group-none').click();
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');

    const isBack = async () => {
        await expect(page).toHaveURL(/\/reviews$/);
        await expect(page.getByTestId('reviews-view')).toContainText('All open');
        await expect(page.getByTestId('review-section-asked')).toHaveCount(0);
    };
    const row = page.locator(`a[href="${address}"]`);

    await row.click();
    await expect(page).toHaveURL(address);
    await expect(page.getByTestId('rail-reviews-badge')).toHaveText('7');
    yak.props.reviewCount = 6;
    yak.live.send('private-user.1', 'pull-requests.changed', { props: ['reviewList', 'reviewCount'] });
    await expect(page.getByTestId('rail-reviews-badge')).toHaveText('6');

    await page.getByRole('link', { name: 'All reviews' }).click();
    await isBack();
    await row.click();
    await expect(page.getByTestId('review-page')).toBeVisible();
    await page.keyboard.press('g');
    await page.keyboard.press('r');
    await isBack();
    await row.click();
    await expect(page).toHaveURL(address);
    await page.goBack();
    await isBack();
});

test('follows a change on GitHub while it is open', async ({ yak, page }) => {
    await yak.open('reviews/list');
    await expect(page.getByTestId('rail-reviews-badge')).toHaveText('7');

    yak.props.reviewCount = 2;
    await expect(async () => {
        yak.live.send(`private-user.${yak.props.auth.user.id}`, 'pull-requests.changed', { props: ['reviewList', 'reviewCount'] });
        await expect(page.getByTestId('rail-reviews-badge')).toHaveText('2', { timeout: 500 });
    }).toPass();
});
