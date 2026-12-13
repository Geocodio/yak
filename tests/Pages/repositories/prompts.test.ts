import { expect, test } from '../support/yak.ts';

const prompt = 'prompts/index';

test.beforeEach(({ yak }) => {
    yak.answer('POST', '/prompts/*/preview', () => ({ json: yak.props.preview }));
});

test('opens the concerns prompt in the editor, with the prompt list', async ({ yak, page }) => {
    await yak.open(prompt);

    await expect(page.getByText('Repository Concerns').first()).toBeVisible();
    await expect(page.getByText('System Rules')).toBeVisible();
    await expect(page.getByTestId('prompt-editor').locator('.cm-content')).toBeVisible();
});

test('saves the changed prompt with the content of the editor', async ({ yak, page }) => {
    await yak.open(prompt);
    const editor = page.getByTestId('prompt-editor').locator('.cm-content');

    await editor.click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.type(' Also name the owner.');
    await page.getByTestId('save-button').click();

    const sent = await yak.waitForSent('PUT', '/prompts/tasks-risk-profile');
    expect(sent.body.content).toContain('Also name the owner.');
    expect(sent.body.content.startsWith(yak.props.prompt.content.slice(0, 40))).toBe(true);
});

test('loads another prompt when it is picked in the list', async ({ yak, page }) => {
    await yak.open(prompt);
    yak.answer('GET', '/prompts/tasks-linear-fix', (sent) => {
        yak.props.prompt = { ...yak.props.prompt, slug: 'tasks-linear-fix', label: 'Linear Fix' };

        return { json: { component: 'Prompts/Index', url: sent.path, version: null, props: yak.props }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    });

    await page.getByTestId('prompt-item-tasks-linear-fix').click();

    await expect(page.getByText('Linear Fix').first()).toBeVisible();
    await expect(page).toHaveURL(/\/prompts\/tasks-linear-fix$/);
});

test('shows the merge editor when the diff view is switched on', async ({ yak, page }) => {
    await yak.open(prompt);
    await expect(page.getByTestId('prompt-diff')).toHaveCount(0);

    await page.getByTestId('toggle-diff').click();

    await expect(page.getByTestId('prompt-diff')).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('is an edit or preview toggle', async ({ yak, page }) => {
        await yak.open(prompt);

        await expect(page.getByTestId('prompt-pane-toggle')).toBeVisible();
        await expect(page.getByTestId('prompt-editor')).toBeVisible();
        await expect(page.getByTestId('prompt-preview')).toBeHidden();

        await page.getByTestId('prompt-pane-preview').click();

        await expect(page.getByTestId('prompt-preview')).toBeVisible();
        await expect(page.getByTestId('prompt-editor')).toBeHidden();
    });
});
