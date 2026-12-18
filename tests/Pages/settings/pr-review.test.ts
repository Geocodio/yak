import { expect, test } from '../support/yak.ts';

/* The resolver, the validation and who may save are checked in tests/Feature/Settings/PrReviewSettingsTest.php. */
test('the PR review settings show the values every repository starts from, mark a change and save it', async ({ yak, page }) => {
    await yak.open('settings/pr-review');

    await expect(page.getByLabel('Large change threshold')).toHaveValue('1000');
    await expect(page.getByLabel('Shared account usage cap')).toHaveValue('80');
    await expect(page.getByTestId('deep-specialist-performance')).toContainText('When the diff fits');
    await expect(page.getByTestId('deep-large_change_lines-marker')).toHaveCount(0);

    await page.getByLabel('Large change threshold').fill('600');
    await expect(page.getByTestId('deep-large_change_lines-marker')).toContainText('Changed');
    await page.getByRole('switch', { name: 'Tests on' }).click();
    await expect(page.getByTestId('deep-specialist-tests-marker')).toContainText('Changed');
    await page.getByTestId('pr-review-save').click();

    expect((await yak.waitForSent('PUT', '/settings/pr-review')).body).toMatchObject({ large_change_lines: 600, max_account_usage: 0.8, risk_trigger: true, specialists: { tests: { enabled: false } } });
});

test('the deep review overrides of a repository show the global value until overridden, reset one and override one specialist value', async ({ yak, page }) => {
    await yak.open('settings/repository-review', (props) => {
        props.repository.prReviewEnabled = true;
        props.deepReview.global.large_change_lines = 600;
        props.deepReview.overrides = { large_change_lines: 300 };
    });
    const card = page.getByTestId('deep-review-overrides');

    await expect(card.getByLabel('Large change threshold')).toHaveValue('300');
    await expect(card.getByTestId('deep-large_change_lines-marker')).toContainText('Overrides global');
    await expect(card.getByTestId('deep-risk_trigger-marker')).toHaveCount(0);
    await card.getByTestId('deep-large_change_lines-reset').click();
    await expect(card.getByLabel('Large change threshold')).toHaveValue('600');
    await expect(card.getByTestId('deep-large_change_lines-marker')).toHaveCount(0);

    await expect(card.getByTestId('deep-specialist-security-marker')).toHaveCount(0);
    await card.getByLabel('Security runs', { exact: true }).fill('4');
    await expect(card.getByTestId('deep-specialist-security-marker')).toContainText('Overrides global');
    await card.getByTestId('deep-overrides-save').click();

    expect((await yak.waitForSent('PUT', /\/repos\/.+\/review-deep-settings$/)).body).toEqual({ specialists: { security: { runs: 4 } } });
});
