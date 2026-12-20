import { expect, test } from '../support/yak.ts';

test.describe('the board, polished', () => {
    test('says Paused beside the switch of a paused automation, and On beside a working one', async ({ yak, page }) => {
        await yak.open('automation-board/paused');
        await expect(page.getByTestId('automation-state')).toHaveText('Paused');
    });

    test('says On beside the switch of a working automation, and names the strip Needs you', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight');

        await expect(page.getByTestId('automation-state')).toHaveText('On');
        await expect(page.getByRole('heading', { name: 'Needs you' })).toBeVisible();
        await expect(page.getByTestId('needs-pill')).toHaveText('Needs you: 1 draft, 1 suggestion');
    });

    test('shows no run count on the When box of a board that has not run', async ({ yak, page }) => {
        await yak.open('automation-board/fresh');
        await expect(page.getByTestId('box-when')).not.toContainText('0 runs');
    });

    test('asks before it resets a built-in to its own version', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/built-in', undefined, undefined, (change) => {
            change.props.automation.canEdit = true;
        });
        yak.answer('POST', /^\/automations\/[^/]+\/reset$/, () => undefined);

        await page.getByTestId('builtin-reset').click();
        await expect(page.getByRole('alertdialog')).toContainText("Reset to Yak's version?");
        expect(yak.sentTo('POST', /\/reset$/)).toHaveLength(0);

        await page.getByTestId('builtin-reset-confirm').click();
        const sent = await yak.waitForSent('POST', new RegExp(`^/automations/${saved.props.automation.id}/reset$`));
        expect(sent).toBeDefined();
    });

    test('words the versions as the board does, with a summary and an expandable row', async ({ yak, page }) => {
        await yak.open('automation-board/fortnight', undefined, undefined, (saved) => {
            saved.props.versions[1].card.startMode = 'by_itself';
            saved.props.versions[0].card.startMode = 'draft';
            saved.props.versions[0].parentNumber = saved.props.versions[1].number;
        });

        await page.getByTestId('versions-button').click();
        const newest = page.getByTestId(`version-${3}`);
        await expect(newest.getByRole('button', { name: /Version 3/ })).toHaveAttribute('aria-expanded', 'true');
        await expect(newest).toContainText('Starting threads');
        await expect(newest).toContainText('By itself');
        await expect(newest).toContainText('Asks first');
        await expect(newest).not.toContainText('by_itself');
        await expect(page.getByTestId('version-summary-3')).toContainText('changed');
    });
});
