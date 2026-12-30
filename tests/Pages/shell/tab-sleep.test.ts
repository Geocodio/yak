import type { Page } from 'playwright/test';
import { appOrigin, openSharedFile, previewTab, serveFrames } from '../files/helpers.ts';
import { expect, test } from '../support/yak.ts';
import { openPalette } from './helpers.ts';

/** The Mac app's bridge, which a browser does not have. */
async function openInMacApp(page: Page): Promise<void> {
    await page.addInitScript(() => {
        Object.assign(globalThis, { yakDesktop: { version: '1.0.0', setTabStatus: () => {}, restartToUpdate: () => {}, onUpdateReady: () => () => {} } });
    });
}

const canSleep = (page: Page) => page.evaluate(() => (globalThis as { yakCanSleep?: () => boolean }).yakCanSleep?.());

test('a thread that holds nothing of the person may sleep, one with a message half written may not', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/composer/idle');
    const field = page.getByTestId('thread-composer').locator('textarea').first();

    await expect(field).toBeVisible();
    expect(await canSleep(page)).toBe(true);

    await field.fill('Also cover the empty state');
    expect(await canSleep(page)).toBe(false);

    await field.fill('');
    await expect.poll(() => canSleep(page)).toBe(true);
});

test('a message that waits for a connection keeps the tab awake until it is sent', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/composer/idle');
    yak.answer('POST', '/threads/thread01/messages', { status: 503 });
    await page.getByTestId('thread-composer-input').fill('Hello');
    await page.getByTestId('thread-send').click();
    await expect(page.getByTestId('thread-message-unsent-status')).toContainText('Waiting for a connection.');
    expect(await canSleep(page)).toBe(false);

    yak.answer('POST', '/threads/thread01/messages', { json: { status: 'sent' } });
    await page.clock.fastForward(5000);
    await expect(page.getByTestId('thread-message-unsent')).toHaveCount(0);
    await expect.poll(() => canSleep(page)).toBe(true);
});

test('a picked answer keeps the tab awake until it is sent', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/questions/clarification');
    const answer = page.getByTestId('question-scope').getByText('Small');

    await expect(answer).toBeVisible();
    expect(await canSleep(page)).toBe(true);

    await answer.click();
    await expect.poll(() => canSleep(page)).toBe(false);
});

test('a repository card keeps the tab awake only while a repository is picked', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/families/awaiting-repository');
    const repository = page.getByTestId('repository-option').first();

    await expect(repository).toBeVisible();
    expect(await canSleep(page)).toBe(true);

    await repository.click();
    await expect.poll(() => canSleep(page)).toBe(false);

    await repository.click();
    await expect.poll(() => canSleep(page)).toBe(true);
});

test('an open question lets the tab sleep again once it is answered', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/conversation/question');
    yak.answer('POST', '/threads/thread01/open-questions', () => {
        yak.props.openQuestions = [];
    });
    const option = page.getByTestId('open-question-option').first();

    await option.click();
    await expect(page.getByTestId('open-question-position')).toContainText('2 of 2');
    expect(await canSleep(page)).toBe(false);

    await option.click();
    await expect(page.getByTestId('open-question')).toHaveCount(0);
    await expect.poll(() => canSleep(page)).toBe(true);
});

for (const { name, close } of [
    { name: 'a teammate answers the question', close: { isSent: true, answer: { choices: ['Include them'], other: null, byName: 'Priya Shah', at: '2026-03-02T09:31:00+00:00' } } },
    { name: 'Yak withdraws the question', close: { removedReason: 'The code settled it.' } },
]) {
    test(`a picked review answer lets the tab sleep again once ${name}`, async ({ yak, page }) => {
        await openInMacApp(page);
        await yak.open('thread/reviews/state-questions');
        await page.getByTestId('review-bar-action').click();
        const answer = page.getByTestId('review-question-s1').getByRole('radio', { name: 'Leave them out' });
        await expect(answer).toBeVisible();
        expect(await canSleep(page)).toBe(true);

        await answer.click();
        await expect.poll(() => canSleep(page)).toBe(false);

        // The answer waits in the page while another item is open, so nothing of the question is on the screen.
        await page.getByTestId('review-item-finding:1').click();
        await expect(answer).toHaveCount(0);
        expect(await canSleep(page)).toBe(false);

        Object.assign(yak.props.reviews.address.questions.steps[0], close);
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'question-closed' });
        await expect.poll(() => canSleep(page)).toBe(true);
    });
}

test('an answer a teammate gave first does not come back with the next answer', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/reviews/state-questions');
    const steps = yak.props.reviews.address.questions.steps;
    const sent = { isSent: true, answer: { choices: [steps[0].options[0].label], other: null, byName: 'Priya Shah', at: '2026-03-02T09:31:00+00:00' } };
    yak.answer('POST', '/threads/thread01/review-questions/1/send', () => void Object.assign(steps[1], sent));
    await page.getByTestId('review-bar-action').click();
    const [first, second] = [page.getByTestId('review-question-s1'), page.getByTestId('review-question-s2')];

    await first.getByRole('radio').first().click();
    Object.assign(steps[0], sent);
    yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'teammate-answered' });
    await expect(first).toHaveAttribute('data-sent', 'true');

    await page.getByTestId('review-question-step-s2').click();
    await second.getByRole('radio').first().click();
    await expect.poll(() => canSleep(page)).toBe(false);
    await page.getByTestId('review-send-answer').click();

    await expect(page.getByTestId('review-question-s3')).toBeVisible();
    await expect.poll(() => canSleep(page)).toBe(true);
});

test('a sub-thread open beside the thread keeps the tab awake', async ({ yak, page }) => {
    await openInMacApp(page);
    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open('thread/families/stack');
    const subThread = page.getByTestId('work-row-sct00001').getByRole('button');

    await expect(subThread).toBeVisible();
    expect(await canSleep(page)).toBe(true);

    await subThread.click();
    await expect(page.getByTestId('sub-thread-frame')).toBeAttached();
    expect(await canSleep(page)).toBe(false);
});

test('an open terminal keeps the tab awake', async ({ yak, page }) => {
    await openInMacApp(page);
    yak.answer('POST', '/threads/thread01/terminal-sessions', { json: { url: 'wss://bridge.example.test/terminal/ws?token=one' } });
    await page.routeWebSocket(/terminal\/ws/, (socket) => socket.send(Buffer.from('$ ')));
    await yak.open('thread/changes/terminal');

    await expect(page.getByTestId('thread-dock-toggles')).toBeVisible();
    expect(await canSleep(page)).toBe(true);

    await page.getByTestId('thread-dock-toggle-terminal').click();
    await expect(page.locator('.xterm')).toBeVisible();
    expect(await canSleep(page)).toBe(false);
});

test('a page someone made keeps the tab awake while it is open', async ({ yak, page }) => {
    await openInMacApp(page);
    serveFrames(yak);
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);

    await expect(page.getByTestId('output-frame')).toBeVisible();
    expect(await canSleep(page)).toBe(false);

    await page.getByTestId('thread-dock-toggle-preview').click();
    await expect(page.getByTestId('output-frame')).toHaveCount(0);
    expect(await canSleep(page)).toBe(true);
});

test('the app in the preview keeps the tab awake', async ({ yak, page }) => {
    await openInMacApp(page);
    serveFrames(yak);
    const app = { name: 'web', url: `${appOrigin}/`, path: '/', isDefault: true, hasApi: false };
    await yak.open('thread/files/editor', (props) => {
        Object.assign(props.thread.preview, { apps: [app], state: 'ready' });
        Object.assign(props.thread.preview.targets[0], { apps: [app], state: 'ready' });
        delete props.appNotes;
    }, previewTab);

    await expect(page.getByTestId('preview-frame')).toBeVisible();
    // The address counts as text in a field, so only an empty one shows that the frame itself matters.
    await page.getByTestId('preview-path').fill('');
    expect(await canSleep(page)).toBe(false);
});

test('an open dialog keeps the tab awake', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/composer/idle');
    await expect(page.getByTestId('thread-composer')).toBeVisible();

    await openPalette(page);
    expect(await canSleep(page)).toBe(false);

    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(await canSleep(page)).toBe(true);
});

test('an open confirmation keeps the tab awake', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/families/awaiting-repository');

    await page.getByTestId('repository-cancel').click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    expect(await canSleep(page)).toBe(false);
});

test('an edited API request keeps the tab awake, also when the panel is closed', async ({ yak, page }) => {
    await openInMacApp(page);
    await yak.open('thread/api-requests', undefined, previewTab);
    const toggle = page.getByTestId('thread-dock-toggle-preview');
    const value = page.getByLabel('min_total value', { exact: true });
    const openRequest = async () => {
        await page.getByTestId('preview-view-requests').click();
        await page.getByTestId('api-request-item-apireq01').click();
        await expect(value).toHaveValue('0.8');
    };
    await openRequest();

    await toggle.click();
    await expect(value).toHaveCount(0);
    expect(await canSleep(page)).toBe(true);

    await toggle.click();
    await openRequest();
    await value.fill('0.5');
    await toggle.click();
    await expect(value).toHaveCount(0);
    expect(await canSleep(page)).toBe(false);
});

test('a browser tab has nothing to ask', async ({ yak, page }) => {
    await yak.open('thread/composer/idle');

    expect(await canSleep(page)).toBeUndefined();
});
