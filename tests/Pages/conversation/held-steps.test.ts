import type { Page } from 'playwright/test';
import { expect, savedPage, test } from '../support/yak.ts';

const card = (page: Page) => page.getByTestId('held-step-card');
const answers = (page: Page) => page.getByTestId('held-step-answers').getByRole('button');
const answerUrl = /^\/threads\/thread01\/holds\/[^/]+\/answer$/;

test('an open held step shows the step, why it waits, and the three answers', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step');

    await expect(card(page)).toContainText('Push branch yak/fix-ci');
    await expect(page.getByTestId('held-step-kind')).toHaveText('Held');
    await expect(page.getByTestId('held-step-command')).toContainText('git push origin yak/fix-ci');
    await expect(page.getByTestId('held-step-facts')).toContainText('Similar stepsPush to yak/fix-ci');
    await expect(page.getByTestId('held-step-facts')).toContainText('Result said');
    await expect(answers(page)).toHaveText(['Allow once', 'Allow similar steps in this thread', "Don't allow"]);
    await expect(page.getByTestId('held-step-foot')).toContainText('Dana, Sam can answer');
});

test('a safety check offers Don\'t allow first and Allow once, never similar steps', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-safety');

    await expect(page.getByTestId('held-step-kind')).toHaveText('Safety check');
    await expect(answers(page)).toHaveText(["Don't allow", 'Allow once']);
    await expect(page.getByTestId('held-step-facts')).toHaveCount(0);
});

test('a step that cannot be allowed says Yak skipped it and offers no answer', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-blocked');

    await expect(page.getByTestId('held-step-kind')).toHaveText('Blocked');
    await expect(page.getByTestId('held-step-foot')).toContainText('Yak skipped this step');
    await expect(page.getByTestId('held-step-answers')).toHaveCount(0);
});

test('a viewer without write access sees who can answer and no answers', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-readonly');

    await expect(card(page)).toBeVisible();
    await expect(page.getByTestId('held-step-answers')).toHaveCount(0);
    await expect(page.getByTestId('held-step-foot')).toContainText('Dana, Sam can answer');
    await expect(page.getByTestId('held-step-foot').locator('svg.lucide-lock')).toHaveCount(1);
});

test('Allow once sends the answer, keeps every answer off while it goes, then folds the card to a row', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step');
    let release: () => void = () => {};
    yak.answer('POST', answerUrl, () => new Promise((resolve) => {
        release = () => resolve({ status: 204, body: '' });
    }));

    await page.getByTestId('held-step-allow-once').click();

    const sent = await yak.waitForSent('POST', answerUrl);
    expect(sent.body).toEqual({ answer: 'allow_once' });
    await expect(page.getByTestId('held-step-allow-once')).toHaveAttribute('aria-busy', 'true');
    for (const button of await answers(page).all()) {
        await expect(button).toBeDisabled();
    }

    release();

    await expect(card(page)).toHaveCount(0);
    await expect(page.getByTestId('held-step-row')).toContainText('Push branch yak/fix-ci · Allowed once');
    await expect(page.getByTestId('held-step-row').locator('summary')).toBeFocused();
});

test('a send that fails keeps the card, says so, and Retry sends the same answer again', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step');
    yak.answer('POST', answerUrl, { status: 500, json: { message: 'Server Error' } });

    await page.getByTestId('held-step-dont-allow').click();

    await expect(page.getByTestId('held-step-error')).toContainText("Couldn't send");
    await expect(page.getByTestId('held-step-retry')).toBeFocused();
    await expect(page.getByTestId('held-step-dont-allow')).toBeEnabled();

    yak.answer('POST', answerUrl, { status: 204, body: '' });
    await page.getByTestId('held-step-retry').click();

    await expect(page.getByTestId('held-step-row')).toContainText('Not allowed');
    expect(yak.sentTo('POST', answerUrl).map((sent) => sent.body)).toEqual([{ answer: 'dont_allow' }, { answer: 'dont_allow' }]);
});

test('Allow similar opens the sentence with the draft selected; Enter sends it', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step');
    yak.answer('POST', answerUrl, { status: 204, body: '' });

    await page.getByTestId('held-step-allow-similar').click();

    const input = page.getByTestId('hold-scope-input');
    await expect(input).toBeFocused();
    await expect(input).toHaveValue('push to yak/fix-ci');
    expect(await input.evaluate((field: HTMLInputElement) => [field.selectionStart, field.selectionEnd])).toEqual([0, 'push to yak/fix-ci'.length]);
    await expect(page.getByTestId('held-step-facts')).not.toContainText('Similar steps');
    await expect(page.getByTestId('hold-scope-editor')).toContainText('For the rest of this thread you may');

    await input.fill('push to branches that start with yak/');
    await input.press('Enter');

    const sent = await yak.waitForSent('POST', answerUrl);
    expect(sent.body).toEqual({ answer: 'allow_similar', scope: 'push to branches that start with yak/' });
    await expect(page.getByTestId('held-step-row')).toContainText('Allowed in this thread');
});

test('Esc leaves the sentence and gives the focus back to Allow similar; an empty scope cannot be sent', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step');

    await page.getByTestId('held-step-allow-similar').click();
    await page.getByTestId('hold-scope-input').fill('   ');
    await expect(page.getByTestId('hold-scope-send')).toBeDisabled();
    await page.getByTestId('hold-scope-input').press('Enter');
    await page.getByTestId('hold-scope-input').press('Escape');

    await expect(page.getByTestId('hold-scope-editor')).toHaveCount(0);
    await expect(page.getByTestId('held-step-allow-similar')).toBeFocused();
    expect(yak.sentTo('POST', answerUrl)).toEqual([]);
});

test('the answers are reached by Tab in order', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step');

    await page.getByTestId('held-step-allow-once').focus();
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('held-step-allow-similar')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('held-step-dont-allow')).toBeFocused();
});

test('an answered step is a row that opens to the step, and the answer is marked as from the held step', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-answered');

    const row = page.getByTestId('held-step-row');
    await expect(row).toContainText('Push branch yak/fix-ci · Allowed once');
    await row.locator('summary').click();
    await expect(row.getByTestId('held-step-command')).toBeVisible();
    await expect(page.getByTestId('thread-message-hold-marker')).toHaveText('From held step');
    await expect(page.getByTestId('thread-message-intent')).toHaveCount(0);
});

test('a step held while the page is open is announced', async ({ yak, page }) => {
    await yak.open('thread/conversation/held-step', (props) => {
        props.holds = [];
    });
    await expect(page.getByTestId('thread-event-state')).toHaveAttribute('data-status', 'live');
    await expect(card(page)).toHaveCount(0);

    yak.props.holds = savedPage('thread/conversation/held-step').props.holds;
    yak.append('hold', { open: true });

    await expect(page.getByRole('status').filter({ hasText: 'Step held: Push branch yak/fix-ci' })).toHaveCount(1);
    await expect(card(page)).toBeVisible();
});
