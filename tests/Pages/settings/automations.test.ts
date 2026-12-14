import { expect, test } from '../support/yak.ts';
import { flash } from './helpers.ts';

type Row = { id: string; name: string; isActive: boolean };
const rowNamed = (yak: { props: { automations: Row[] } }, name: string): Row => yak.props.automations.find((row) => row.name === name) as Row;

test.describe('the automations of a team', () => {
    test('saves a new name from the edit dialog and opens the history of runs', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const row = rowNamed(yak, 'Monday digest');
        yak.answer('PATCH', `/automations/${row.id}`, (sent) => {
            row.name = sent.body.name;
        });
        yak.answer('GET', `/automations/${row.id}/runs`, {
            json: { runs: [{ id: 1, state: 'waiting', headline: 'The last run is still working.', at: '2026-03-02T09:00:00+00:00', threadId: null }] },
        });

        await page.getByRole('button', { name: /Monday digest/ }).first().click();
        await page.getByTestId('automation-change').click();
        await expect(page.getByTestId('automation-edit')).toBeVisible();
        await page.getByTestId('automation-name').fill('Tuesday report');
        await page.getByTestId('automation-save').click();

        expect((await yak.waitForSent('PATCH', `/automations/${row.id}`)).body).toMatchObject({ name: 'Tuesday report', prompt: 'Look at the weekly report and tell me what changed.' });
        await expect(page.getByTestId('automation-row').getByText('Tuesday report')).toBeVisible();

        await page.getByTestId('automation-history').click();
        await expect(page.getByRole('dialog', { name: 'Runs of Tuesday report' })).toBeVisible();
        await expect(page.getByTestId('automation-runs')).toContainText('The last run is still working.');
    });

    test('says what happened each time a person tries it now', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const row = rowNamed(yak, 'Monday digest');
        yak.answer('POST', `/automations/${row.id}/run-now`, () => {
            flash(yak, { success: 'It started a run.' });
        });

        await page.getByRole('button', { name: /Monday digest/ }).first().click();
        await page.getByTestId('automation-try').click();
        await expect(page.getByLabel('Notifications').getByText('It started a run.')).toBeVisible();
        expect((await yak.waitForSent('POST', `/automations/${row.id}/run-now`)).body).toMatchObject({ revision: expect.any(String) });

        yak.answer('POST', `/automations/${row.id}/run-now`, () => {
            flash(yak, { error: 'The last run is still working.' });
        });
        await page.getByTestId('automation-try').click();
        await expect(page.getByLabel('Notifications').getByText('The last run is still working.')).toBeVisible();
    });

    test('shows a toast and keeps the draft off when it changed behind the open page', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const draft = rowNamed(yak, 'Weekly report');
        yak.answer('POST', `/automations/${draft.id}/toggle`, () => {
            yak.props.errors = { revision: 'This draft changed. Look at it again.' };
        });

        await page.getByTestId('draft-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${draft.id}/toggle`)).body).toMatchObject({ on: true, revision: expect.any(String) });
        await expect(page.getByLabel('Notifications').getByText('This draft changed. Look at it again.')).toBeVisible();
        await expect(page.getByTestId('automation-draft')).toBeVisible();
    });

    test('shows the notice in place of the switch of a call automation that is off, in a Mac session', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.isDesktopSession = true;
            const rows = props.automations as Row[] & { trigger: string }[];
            const digest = rows.find((row) => row.name === 'Monday digest') as Row & { trigger: string };
            digest.trigger = 'call';
            digest.isActive = false;
            const draft = rows.find((row) => row.name === 'Weekly report') as Row & { trigger: string };
            draft.trigger = 'call';
        });

        await expect(page.getByTestId('automation-row').filter({ hasText: 'Monday digest' }).getByTestId('desktop-notice')).toContainText('Use your browser for this');
        await expect(page.getByTestId('automation-row').filter({ hasText: 'Monday digest' }).getByTestId('automation-switch')).toHaveCount(0);
        await expect(page.getByTestId('automation-draft').getByTestId('desktop-notice')).toContainText('Use your browser for this');
        await expect(page.getByTestId('draft-turn-on')).toHaveCount(0);
        await expect(page.getByTestId('automation-row').filter({ hasText: 'A very long name' }).getByTestId('automation-switch')).toBeVisible();
    });

    test('keeps the disabled switch, without the notice, of a call automation that the person may not change', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.isDesktopSession = true;
            const digest = (props.automations as (Row & { trigger: string; canEdit: boolean })[]).find((row) => row.name === 'Monday digest') as Row & { trigger: string; canEdit: boolean };
            digest.trigger = 'call';
            digest.isActive = false;
            digest.canEdit = false;
        });

        const row = page.getByTestId('automation-row').filter({ hasText: 'Monday digest' });
        await expect(row.getByTestId('automation-switch')).toBeDisabled();
        await expect(row.getByTestId('desktop-notice')).toHaveCount(0);
    });

    test('keeps the switch of a call automation in a browser session', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            const digest = (props.automations as (Row & { trigger: string })[]).find((row) => row.name === 'Monday digest') as Row & { trigger: string };
            digest.trigger = 'call';
            digest.isActive = false;
        });

        await expect(page.getByTestId('automation-row').filter({ hasText: 'Monday digest' }).getByTestId('automation-switch')).toBeVisible();
        await expect(page.getByTestId('desktop-notice')).toHaveCount(0);
    });

    test('shows an admin only the name of an automation on a personal account, who may turn it off and delete it', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const row = rowNamed(yak, 'My review list');
        const item = page.getByTestId('automation-name-only');

        await expect(item).toContainText('My review list');
        await expect(item).toContainText('Only Priya Shah sees what it does.');
        await expect(page.getByText('A private prompt')).toHaveCount(0);
        await expect(item.getByRole('button', { name: 'Delete My review list' })).toBeVisible();

        yak.answer('POST', `/automations/${row.id}/toggle`, () => {
            row.isActive = false;
        });
        await item.getByTestId('automation-switch').click();
        expect((await yak.waitForSent('POST', `/automations/${row.id}/toggle`)).body).toMatchObject({ on: false });
        await expect(item.getByTestId('automation-switch')).toHaveAttribute('aria-checked', 'false');
        await expect(item.getByTestId('automation-switch')).toHaveAttribute('title', 'Only Priya Shah can turn it on');

        yak.answer('DELETE', `/automations/${row.id}`, () => {
            yak.props.automations = yak.props.automations.filter((each: Row) => each.id !== row.id);
        });
        await item.getByTestId('name-only-delete').click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
        await yak.waitForSent('DELETE', `/automations/${row.id}`);
        await expect(page.getByTestId('automation-name-only')).toHaveCount(0);
        await expect(page.getByTestId('automation-draft')).toBeVisible();
    });
});

test.describe('the automation that a thread proposed', () => {
    test('turns on from the card in the thread and says so afterwards', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed');
        const card = yak.props.automationCard;
        yak.answer('POST', `/automations/${card.id}/toggle`, () => {
            card.isActive = true;
        });

        await expect(page.getByTestId('thread-automation-card')).toContainText('Not on yet');
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/toggle`)).body).toMatchObject({ on: true, revision: card.revision });
        await expect(page.getByTestId('thread-automation-on')).toContainText('Weekly report is on.');
        await expect(page.getByTestId('thread-automation-card')).toHaveCount(0);
    });
});
