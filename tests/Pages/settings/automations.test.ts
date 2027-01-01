import { expect, test } from '../support/yak.ts';
import { flash } from './helpers.ts';

test.describe('the settings of automations', () => {
    test('an admin saves the limits, cut by a ceiling they set', async ({ yak, page }) => {
        await yak.open('settings/automations-admin');
        yak.answer('PUT', '/settings/automations', () => {
            flash(yak, { success: 'Limits saved.' });
        });
        const save = page.getByTestId('limits-save');

        await expect(save).toBeDisabled();
        await page.getByLabel('Runs per day, default').fill('8');
        await page.getByLabel('Runs per day, ceiling').fill('6');
        await page.getByTestId('limit-event_batch').getByRole('button', { name: 'Hourly' }).click();
        await expect(save).toBeEnabled();
        await save.click();

        const sent = (await yak.waitForSent('PUT', '/settings/automations')).body;
        expect(sent.defaults).toMatchObject({ runs_per_day: '8', event_batch: 'hour', threads_per_run: '3' });
        expect(sent.ceilings).toMatchObject({ runs_per_day: '6', open_at_once: '15' });
        await expect(page.getByLabel('Notifications').getByText('Limits saved.')).toBeVisible();
    });

    test('keeps the save button off while a limit is not a whole number, and goes back to what Yak ships', async ({ yak, page }) => {
        await yak.open('settings/automations-admin');
        const save = page.getByTestId('limits-save');

        await page.getByLabel('Threads per run, default').fill('0');
        await expect(save).toBeDisabled();
        await expect(page.getByLabel('Threads per run, default')).toHaveAttribute('aria-invalid', 'true');
        await page.getByLabel('Threads per run, default').fill('2');
        await expect(save).toBeEnabled();
        await page.getByRole('button', { name: 'Back to what Yak ships' }).click();
        await expect(page.getByLabel('Threads per run, default')).toHaveValue('3');
        await expect(save).toBeDisabled();
    });

    test('an admin saves the budget of pull requests of a repository', async ({ yak, page }) => {
        await yak.open('settings/automations-admin');
        yak.answer('PUT', '/repos/acme/docs/automation-budget', (sent) => {
            yak.props.repositories.find((repository: { slug: string }) => repository.slug === 'acme/docs').prBudget = sent.body.automation_pr_budget;
        });
        const row = page.getByTestId('pr-budget-row').filter({ hasText: 'acme/docs' });

        await expect(row.getByRole('button', { name: 'Save' })).toBeDisabled();
        await row.getByLabel('Pull request budget of acme/docs').fill('2');
        await row.getByRole('button', { name: 'Save' }).click();

        expect((await yak.waitForSent('PUT', '/repos/acme/docs/automation-budget')).body).toEqual({ automation_pr_budget: 2 });
        await expect(row.getByRole('status')).toHaveText('Saved');
    });

    test('a person saves when and how they get the digest', async ({ yak, page }) => {
        await yak.open('settings/automations-admin');
        yak.answer('PUT', '/settings/digest', () => undefined);

        await expect(page.getByTestId('digest-time')).toHaveValue('08:30');
        await expect(page.getByRole('button', { name: 'In Yak' })).toHaveCount(0);
        await page.getByTestId('digest-time').fill('17:00');
        await page.getByRole('button', { name: 'Email' }).click();
        await expect(page.getByText('To the address you sign in with.')).toBeVisible();
        await page.getByTestId('digest-save').click();

        expect((await yak.waitForSent('PUT', '/settings/digest')).body).toEqual({ is_enabled: true, send_at: '17:00', channel: 'email', timezone: 'Europe/Copenhagen' });
    });

    test('turns the digest off, and then asks nothing more of its time', async ({ yak, page }) => {
        await yak.open('settings/automations-admin');
        yak.answer('PUT', '/settings/digest', () => undefined);

        await page.getByRole('switch', { name: 'Send me the digest' }).click();
        await expect(page.getByTestId('digest-time')).toBeDisabled();
        await page.getByTestId('digest-save').click();

        expect((await yak.waitForSent('PUT', '/settings/digest')).body).toMatchObject({ is_enabled: false });
    });

    test('a member reads the limits and sets their digest, without budgets', async ({ yak, page }) => {
        await yak.open('settings/automations-member');

        await expect(page.getByTestId('digest-settings')).toBeVisible();
        await expect(page.getByLabel('Runs per day, default')).toBeDisabled();
        await expect(page.getByTestId('limits-save')).toHaveCount(0);
        await expect(page.getByTestId('pr-budgets')).toHaveCount(0);
    });
});
