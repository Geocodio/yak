import { expect, test } from '../support/yak.ts';

test.describe('the PR review settings', () => {
    test('shows the values every repository starts from and saves a change', async ({ yak, page }) => {
        await yak.open('settings/pr-review');

        await expect(page.getByLabel('Large change threshold')).toHaveValue('1000');
        await expect(page.getByLabel('Shared account usage cap')).toHaveValue('80');
        await expect(page.getByTestId('deep-specialist-logic')).toContainText('Logic');
        await expect(page.getByTestId('deep-specialist-performance')).toContainText('When the diff fits');
        await expect(page.getByTestId('deep-large_change_lines-marker')).toHaveCount(0);

        await page.getByLabel('Large change threshold').fill('600');
        await expect(page.getByTestId('deep-large_change_lines-marker')).toContainText('Changed');
        await page.getByTestId('pr-review-save').click();

        expect((await yak.waitForSent('PUT', '/settings/pr-review')).body).toMatchObject({ large_change_lines: 600, max_account_usage: 0.8, risk_trigger: true });
    });

    test('sends a specialist that was switched off', async ({ yak, page }) => {
        await yak.open('settings/pr-review');

        await page.getByRole('switch', { name: 'Tests on' }).click();
        await expect(page.getByTestId('deep-specialist-tests-marker')).toContainText('Changed');
        await page.getByTestId('pr-review-save').click();

        expect((await yak.waitForSent('PUT', '/settings/pr-review')).body).toMatchObject({ specialists: { tests: { enabled: false } } });
    });
});

test.describe('the deep review overrides of a repository', () => {
    test('shows the global value until the repository overrides it, then offers to reset it', async ({ yak, page }) => {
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
        await card.getByTestId('deep-overrides-save').click();

        const sent = await yak.waitForSent('PUT', /\/repos\/.+\/review-deep-settings$/);
        expect(sent.body).toEqual({});
    });

    test('overrides one specialist value only', async ({ yak, page }) => {
        await yak.open('settings/repository-review', (props) => {
            props.repository.prReviewEnabled = true;
        });
        const card = page.getByTestId('deep-review-overrides');

        await expect(card.getByTestId('deep-specialist-security-marker')).toHaveCount(0);
        await card.getByLabel('Security runs', { exact: true }).fill('4');
        await expect(card.getByTestId('deep-specialist-security-marker')).toContainText('Overrides global');
        await card.getByTestId('deep-overrides-save').click();

        const sent = await yak.waitForSent('PUT', /\/repos\/.+\/review-deep-settings$/);
        expect(sent.body).toEqual({ specialists: { security: { runs: 4 } } });
    });

    test('keeps the form read-only for someone who cannot manage repositories', async ({ yak, page }) => {
        await yak.open('settings/repository-review', (props) => {
            props.repository.prReviewEnabled = true;
            props.canManage = false;
        });
        const card = page.getByTestId('deep-review-overrides');

        await expect(card.getByLabel('Large change threshold')).toBeDisabled();
        await expect(card.getByTestId('deep-overrides-save')).toHaveCount(0);
    });
});
