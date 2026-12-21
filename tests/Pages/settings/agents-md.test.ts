import { expect, test } from '../support/yak.ts';

const SAVE = '/settings/agents-md/personal';

test.describe('the AGENTS.md settings', () => {
    test('keeps the draft of one file while the other is open, and saves it', async ({ yak, page }) => {
        await yak.open('settings/agents-md');
        const loadedAt = yak.props.agentsMd.personal.editedAt;
        yak.answer('PUT', SAVE, (sent) => {
            yak.props.agentsMd.personal = { text: sent.body.text, editedBy: null, editedAt: '2026-03-02T09:31:00+00:00' };
        });

        const editor = page.getByRole('textbox', { name: 'Your AGENTS.md' });
        const save = page.getByTestId('agents-md-personal').getByRole('button', { name: 'Save' });
        await expect(save).toBeDisabled();
        await page.getByRole('button', { name: 'Spell variable names out in full.' }).click();
        await page.getByTestId('agents-md-tile-team').click();
        await expect(page.getByRole('textbox', { name: 'Team AGENTS.md' })).toContainText('Comments say why');
        await expect(editor).toBeHidden();
        await page.getByTestId('agents-md-tile-personal').click();
        await expect(editor).toContainText('- Spell variable names out in full.');
        await save.click();

        const sent = await yak.waitForSent('PUT', SAVE);
        expect(sent.body.text).toMatch(/- Edit files with small changes\.\n- Spell variable names out in full\.$/);
        expect(sent.body.editedAt).toBe(loadedAt);
        await expect(save).toBeDisabled();

        // The next save starts from the version that was just saved.
        await page.getByRole('button', { name: 'Show me a mockup before you write UI code.' }).click();
        await save.click();
        expect((await yak.waitForSent('PUT', SAVE, 2)).body.editedAt).toBe('2026-03-02T09:31:00+00:00');
    });

    test('discards a draft', async ({ yak, page }) => {
        await yak.open('settings/agents-md');

        const editor = page.getByRole('textbox', { name: 'Your AGENTS.md' });
        await page.getByRole('button', { name: 'Spell variable names out in full.' }).click();
        await expect(editor).toContainText('Spell variable names');
        await page.getByTestId('agents-md-personal').getByRole('button', { name: 'Discard' }).click();
        await expect(editor).not.toContainText('Spell variable names');
        await expect(editor).toContainText('Keep replies short');
    });

    test('asks once when both files have changes, and then leaves', async ({ yak, page }) => {
        await yak.open('settings/agents-md');
        yak.serve('settings/profile');
        await page.getByRole('button', { name: 'Spell variable names out in full.' }).click();
        await page.getByTestId('agents-md-tile-team').click();
        await page.getByRole('button', { name: 'Ask before you add a dependency.' }).click();

        await page.getByRole('link', { name: 'Profile' }).click();
        await expect(page.getByText('Leave without saving?')).toHaveCount(1);
        await page.getByTestId('leave-guard-confirm').click();

        await expect(page).toHaveURL(/\/settings\/profile$/);
        await expect(page.getByText('Leave without saving?')).toHaveCount(0);
    });

    test('leaves after one confirmation when Yak was updated in the meantime', async ({ yak, page }) => {
        await yak.open('settings/agents-md');
        const profile = yak.serve('settings/profile');
        let isFirstVisit = true;
        yak.answer('GET', '/settings/profile', () => {
            if (!isFirstVisit) {
                return undefined;
            }

            isFirstVisit = false;

            return { status: 409, headers: { 'X-Inertia-Location': new URL(profile.url, page.url()).href, 'X-Inertia-Version': 'new-release' } };
        });
        const browserPrompts: string[] = [];
        page.on('dialog', (dialog) => { browserPrompts.push(dialog.type()); void dialog.dismiss(); });

        await page.getByRole('button', { name: 'Spell variable names out in full.' }).click();
        await page.getByRole('link', { name: 'Profile' }).click();
        await page.getByTestId('leave-guard-confirm').click();

        await expect(page).toHaveURL(/\/settings\/profile$/);
        expect(browserPrompts).toEqual([]);
    });

    test('still guards the draft when the page that was asked for fails to load', async ({ yak, page }) => {
        await yak.open('settings/agents-md');
        yak.serve('settings/profile');
        yak.answer('GET', '/settings/profile', { status: 500, json: { message: 'Server Error' } });
        const isCloseStopped = () => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));

        await page.getByRole('button', { name: 'Spell variable names out in full.' }).click();
        await page.getByRole('link', { name: 'Profile' }).click();
        const failed = page.waitForResponse((response) => response.status() === 500);
        await page.getByTestId('leave-guard-confirm').click();
        await failed;

        await expect(page.getByText('Leave without saving?')).toHaveCount(0);
        await expect(page).toHaveURL(/\/settings\/agents-md$/);
        expect(await isCloseStopped()).toBe(true);
    });

    test('imports a file on the first visit, and refuses one that is too long', async ({ yak, page }) => {
        await yak.open('settings/agents-md-new');
        await expect(page.getByText('Bring the rules you already use')).toBeVisible();

        const picker = page.getByLabel('Import Your AGENTS.md');
        await picker.setInputFiles({ name: 'huge.md', mimeType: 'text/markdown', buffer: Buffer.from('a'.repeat(20_001)) });
        await expect(page.getByRole('alert')).toContainText('could not import huge.md');
        await picker.setInputFiles({ name: 'CLAUDE.md', mimeType: 'text/markdown', buffer: Buffer.from('# Style\r\n- Be brief\r\n') });

        await expect(page.getByRole('textbox', { name: 'Your AGENTS.md' })).toContainText('- Be brief');
        await expect(page.getByRole('alert')).toHaveCount(0);
        expect(yak.sentTo('PUT', SAVE)).toEqual([]);
    });

    test('starts an empty file from a suggested rule', async ({ yak, page }) => {
        await yak.open('settings/agents-md-new');
        await page.getByRole('button', { name: 'Ask me before you add a dependency.' }).click();

        await expect(page.getByRole('textbox', { name: 'Your AGENTS.md' })).toContainText('- Ask me before you add a dependency.');
        await expect(page.getByRole('button', { name: 'Ask me before you add a dependency.' })).toHaveCount(0);
    });

    test('lets a member read the team file but not change it', async ({ yak, page }) => {
        await yak.open('settings/agents-md', (props) => {
            props.agentsMd.canEditTeam = false;
        });
        await page.getByTestId('agents-md-tile-team').click();

        await expect(page.getByText('Admins can edit')).toBeVisible();
        await expect(page.getByText('Edited by Jane Cooper')).toBeVisible();
        await expect(page.locator('pre').filter({ hasText: 'Comments say why' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Save' })).toHaveCount(0);
    });
});

test.describe('the writing style', () => {
    const SAVE_STYLE = '/settings/writing-style';

    test('imports an output style from Claude Code, saves it, and names it on the tile', async ({ yak, page }) => {
        await yak.open('settings/agents-md');
        yak.answer('PUT', SAVE_STYLE, (sent) => {
            yak.props.agentsMd.writingStyle = { style: sent.body.style, name: sent.body.name, text: sent.body.text, editedAt: '2026-03-02T09:31:00+00:00' };
        });
        const card = page.getByTestId('writing-style');
        await expect(card.getByRole('radio', { name: 'Default' })).toBeChecked();
        await expect(card.getByRole('textbox', { name: 'Your own writing style' })).toHaveCount(0);

        const file = '---\nname: Simple Technical\nkeep-coding-instructions: true\n---\n\n# Simple Technical\n- Start with the result.\n';
        await page.getByLabel('Import output style').setInputFiles({ name: 'simple-technical.md', mimeType: 'text/markdown', buffer: Buffer.from(file) });

        await expect(card.getByRole('radio', { name: 'Your own' })).toBeChecked();
        await expect(card.getByTestId('writing-style-name')).toHaveValue('Simple Technical');
        await expect(card.getByRole('textbox', { name: 'Your own writing style' })).toContainText('- Start with the result.');
        await card.getByRole('button', { name: 'Save' }).click();

        const sent = await yak.waitForSent('PUT', SAVE_STYLE);
        expect(sent.body).toEqual({ style: 'custom', name: 'Simple Technical', text: '# Simple Technical\n- Start with the result.', editedAt: null });
        await expect(card.getByRole('button', { name: 'Save' })).toBeDisabled();
        await expect(page.getByTestId('agents-md-tile-personal')).toContainText('writing style: Simple Technical');
    });

    test('switches to a built-in style, and discards the change', async ({ yak, page }) => {
        await yak.open('settings/agents-md');
        const card = page.getByTestId('writing-style');

        await card.getByRole('radio', { name: 'Concise' }).check();
        await card.getByRole('button', { name: 'Discard' }).click();
        await expect(card.getByRole('radio', { name: 'Default' })).toBeChecked();

        await page.getByTestId('agents-md-tile-team').click();
        await expect(card).toBeHidden();
        expect(yak.sentTo('PUT', SAVE_STYLE)).toEqual([]);
    });
});
