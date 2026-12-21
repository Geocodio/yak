import { expect, test } from '../support/yak.ts';

test.describe('a script step', () => {
    test('is picked in the check box, written in the code editor, and saved with the card', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight');
        yak.answer('PATCH', /^\/automations\/[^/]+$/, () => undefined);

        await page.getByTestId('box-gate').click();
        await page.getByTestId('inspector').getByRole('combobox', { name: 'Add a check' }).click();
        await page.getByRole('option', { name: 'A script' }).click();

        const editor = page.getByTestId('step-script');
        await expect(editor).toContainText('Exit 78 to stop');
        await editor.getByRole('textbox').click();
        await page.keyboard.press('ControlOrMeta+End');
        await page.keyboard.type('gh issue list --label stale || exit 78');
        await page.getByTestId('inspector-save').click();

        const sent = await yak.waitForSent('PATCH', new RegExp(`^/automations/${saved.props.automation.id}$`));
        const steps = (sent.body as { steps: { step: string; settings: { script?: string } }[] }).steps;
        expect(steps.map((step) => step.step)).toEqual(['ci_timing', 'script']);
        expect(steps[1].settings.script).toContain('#!/usr/bin/env bash');
        expect(steps[1].settings.script).toContain('gh issue list --label stale || exit 78');
    });

    test('is not offered on a built-in, whose engine never runs it', async ({ yak, page }) => {
        await yak.open('automation-board/built-in', (props) => {
            props.automation.canEdit = true;
        });

        await page.getByTestId('box-gate').click();
        await page.getByTestId('inspector').getByRole('combobox', { name: 'Add a check' }).click();

        await expect(page.getByRole('option').first()).toBeVisible();
        await expect(page.getByRole('option', { name: 'A script' })).toHaveCount(0);
    });

    test('shows how the script of a run ended and what it printed', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight', (props) => {
            props.runs[0].script = { exitCode: 78, output: 'Checked 14 issues.\nNothing is older than a week.\n' };
            props.runs[1].script = { exitCode: 0, output: null };
        });

        await page.getByTestId(`run-cell-${saved.props.runs[0].id}`).click();
        const script = page.getByTestId('run-script');
        await expect(script).toContainText('Nothing to do, exit 78');
        await expect(page.getByTestId('run-script-output')).toHaveText('Checked 14 issues.\nNothing is older than a week.\n');

        await page.getByTestId(`run-cell-${saved.props.runs[1].id}`).click();
        await expect(script).toContainText('Went on, exit 0');
        await expect(script).toContainText('What it printed is not shown for this run.');
    });
});
