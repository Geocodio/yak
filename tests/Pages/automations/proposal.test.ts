import { expect, test } from '../support/yak.ts';

test.describe('the automation that a setup run proposed', () => {
    test('shows each field with its reason, and what it read under a fold', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const card = page.getByTestId('thread-automation-card');

        await expect(card).toContainText('Trim CI run-time');
        await expect(card.getByTestId('draft-row-when')).toContainText('CI config changes a few times a week, so daily is enough.');
        await expect(card.getByTestId('draft-row-in')).toContainText('acme/app');
        await expect(card.getByTestId('draft-row-in')).toContainText('The other repository has a 3 minute CI');
        await expect(card.getByTestId('draft-row-steps')).toContainText('Ci timing');
        await expect(card.getByTestId('draft-row-steps')).toContainText('Skips the run when nothing got slower');
        await expect(card.getByTestId('draft-row-limits')).toContainText('Starts at most 1 thread a run');
        await expect(card.getByTestId('draft-row-limits')).toContainText('One idea at a time');
        await expect(card.getByTestId('draft-row-memory')).toContainText('Median of the last 30 runs on main: 14m 20s');

        await expect(card.getByText('.github/workflows/ci.yml')).toHaveCount(0);
        await card.getByRole('button', { name: /What it read \(2\)/ }).click();
        await expect(card.getByText('.github/workflows/ci.yml')).toBeVisible();
        await expect(card.getByText('github.com/acme/app/actions')).toBeVisible();
    });

    test('marks what asks for more than the plain defaults', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const asks = page.getByTestId('thread-automation-card').getByTestId('draft-ask');

        await expect(asks).toHaveCount(1);
        await expect(asks).toContainText('Rerun ci job');
        await expect(asks).toContainText('Team tools, needs your yes');
        await expect(asks).toContainText('Needed to measure a change twice.');
    });

    test('asks for write tools with unticked boxes, and sends only what the person ticks', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const card = yak.props.automationCard;
        yak.answer('POST', `/automations/${card.id}/proposal/turn-on`, () => {
            card.isActive = true;
        });
        const wanted = page.getByTestId('draft-wanted-writes');
        const box = wanted.getByRole('checkbox', { name: /Rerun job in GitHub/ });

        await expect(wanted).toContainText('Re-runs a failed job to measure a change twice.');
        await expect(box).not.toBeChecked();
        await expect(page.getByTestId('write-picker')).toHaveCount(0);

        await box.click();
        await page.getByTestId('thread-automation-who').getByRole('button', { name: 'Team' }).click();
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/proposal/turn-on`)).body).toEqual({ revision: card.revision, allowedWrites: ['github.rerun_job'], isPrivate: false, timezone: 'UTC' });
        await expect(page.getByTestId('thread-automation-on')).toContainText('Trim CI run-time is on.');
    });

    test('turns on with nothing allowed when nothing is ticked', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const card = yak.props.automationCard;

        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/proposal/turn-on`)).body).toMatchObject({ allowedWrites: [], isPrivate: card.isPrivate });
    });

    test('shows an old draft as it always did, and turns it on the old way', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed');
        const card = yak.props.automationCard;
        yak.answer('POST', `/automations/${card.id}/toggle`, () => {
            card.isActive = true;
        });

        await expect(page.getByTestId('thread-automation-card')).toContainText('Not on yet');
        await expect(page.getByTestId('draft-evidence')).toHaveCount(0);
        await expect(page.getByTestId('draft-wanted-writes')).toHaveCount(0);
        await page.getByTestId('thread-automation-who').getByRole('button', { name: 'Team' }).click();
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/toggle`)).body).toMatchObject({ on: true, revision: card.revision, isPrivate: false, timezone: 'UTC' });
        await expect(page.getByTestId('thread-automation-on')).toContainText('Weekly report is on.');
        await expect(page.getByTestId('thread-automation-card')).toHaveCount(0);
    });
});
