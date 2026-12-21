import { expect, test } from '../support/yak.ts';

test.describe('the sentence under the name of an automation', () => {
    test('opens the side panel of the box a phrase talks about, and keeps the phrase tinted while it is open', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');

        await expect(page.getByTestId('sentence-when')).toBeVisible();
        await page.getByTestId('sentence-where').click();

        await expect(page.getByTestId('inspector')).toHaveAttribute('data-open', 'true');
        await expect(page.getByTestId('inspector-title')).toHaveText('Where');
        await expect(page.getByTestId('sentence-where')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('sentence-when')).toHaveAttribute('aria-pressed', 'false');
    });

    test('can be reached and opened with the keyboard', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');

        await page.getByTestId('sentence-when').focus();
        await page.keyboard.press('Enter');

        await expect(page.getByTestId('inspector')).toHaveAttribute('data-open', 'true');
    });

    test('is plain text for a person who cannot edit', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight', (props) => {
            props.automation.canEdit = false;
        });

        await expect(page.getByTestId('automation-sentence')).toBeVisible();
        await expect(page.getByTestId('automation-sentence').getByRole('button')).toHaveCount(0);
    });
});

test.describe('the list in groups', () => {
    test('puts what failed, is paused or waits for the person under Needs attention, and the rest under Yours, Your team and Built in', async ({ yak, page }) => {
        await yak.open('automations/list');

        await expect(page.getByTestId('automation-group-title')).toHaveText([/^Needs attention/, /^Yours/, /^Your team/, /^Built in/]);
        const group = (key: string) => page.locator(`[data-testid="automation-group"][data-group="${key}"]`).getByTestId('automation-row');
        await expect(group('attention').filter({ hasText: 'Security advisories' })).toHaveCount(1);
        await expect(group('attention').filter({ hasText: 'Pest migration' })).toHaveCount(1);
        await expect(group('attention').filter({ hasText: 'Dependency upgrades' })).toHaveCount(1);
        await expect(group('yours').filter({ hasText: 'Release checklist' })).toHaveCount(1);
        await expect(group('team').filter({ hasText: 'My review list' })).toHaveCount(1);
        await expect(group('built-in').filter({ hasText: 'Fix flaky tests' })).toHaveCount(1);
        await expect(group('attention').filter({ hasText: 'Release checklist' })).toHaveCount(0);
    });

    test('leaves out a group with no rows, and a lone group needs no heading', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await expect(page.getByTestId('automation-group')).toHaveCount(1);
        await expect(page.getByTestId('automation-group-title')).toHaveCount(0);
    });
});
