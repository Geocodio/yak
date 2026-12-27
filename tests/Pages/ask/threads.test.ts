import type { AskMessage } from '@/types/ask';
import { expect, test, type Yak } from '../support/yak.ts';

/* Real work leaves the conversation as a thread, and its readers see only the text that the person saw. */

const started = { id: 'newone01', title: 'Fix the login redirect', url: '/threads/newone01', label: 'Working', tone: 'info' };

function startsThreads(yak: Yak): void {
    yak.answer('POST', '/ask/threads', (sent) => {
        const messages: AskMessage[] = yak.answers['/ask/messages'].messages;
        const known = messages.find((message) => message.id === sent.body.message_id);
        const message = { ...(known ?? { ...messages[1], id: 95, answer: null, answerHtml: null, question: sent.body.description }), thread: { ...started, title: sent.body.title } };
        messages.splice(known === undefined ? messages.length : messages.indexOf(known), known === undefined ? 0 : 1, message);

        return { status: 201, json: { message } };
    });
}

test('clear work starts a thread at once from the palette', async ({ yak, page }) => {
    await yak.open('ask/home');
    startsThreads(yak);
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').fill('fix the login redirect in billing');
    await expect(page.getByTestId('palette-start-thread')).toHaveAttribute('data-selected', 'true');
    await expect(page.getByTestId('palette-start-thread')).toContainText('acme/billing');
    await page.getByTestId('app-palette').press('Enter');

    expect((await yak.waitForSent('POST', '/ask/threads')).body).toMatchObject({ title: 'Fix the login redirect in billing', repo: 'acme/billing', mode: 'fix', message_id: null });
    await expect(page.getByTestId('ask-peek')).toHaveText('Thread started');
    await page.getByTestId('ask-yak').click();
    await expect(page.locator('#ask-95').getByTestId('ask-thread')).toHaveAttribute('href', started.url);
});

test('an answer becomes a thread with the text the person chose', async ({ yak, page }) => {
    await yak.open('ask/home');
    startsThreads(yak);
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-make-thread').first().click();
    await expect(page.getByTestId('ask-draft-readers')).toContainText('Your team can read this thread');
    await page.getByTestId('ask-draft-title').fill('Keep the logs for 60 days');
    await page.getByTestId('ask-draft-fact').last().click();
    await page.getByTestId('ask-draft').getByRole('button', { name: 'Change' }).click();
    await page.getByTestId('ask-draft-start').click();

    const { body } = await yak.waitForSent('POST', '/ask/threads');
    expect(body).toMatchObject({ title: 'Keep the logs for 60 days', repo: 'acme/app', mode: 'fix' });
    expect(body.description).toContain('Errors stay 90 days.');
    expect(body.description).not.toContain('Audit lines never expire.');
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    await expect(page.getByTestId('ask-thread').last()).toContainText('Keep the logs for 60 days');
});

test('a thread that does not start keeps its text, and a second try uses the same key', async ({ yak, page }) => {
    await yak.open('ask/home');
    yak.answer('POST', '/ask/threads', { status: 422, json: { errors: { account: ['Your Claude account is at its limit.'] } } });
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').fill('fix the login redirect');
    await page.getByTestId('app-palette').press('Enter');
    await expect(page.getByTestId('ask-peek')).toHaveText('The thread did not start.');
    await expect(page.getByTestId('ask-sign')).toHaveText('!');
    const first = await yak.waitForSent('POST', '/ask/threads');

    await page.getByTestId('ask-yak').click();
    await expect(page.getByTestId('ask-trouble')).toContainText('Your Claude account is at its limit.');
    startsThreads(yak);
    await page.getByTestId('ask-trouble').getByTestId('ask-again').click();
    await expect(page.locator('#ask-95')).toBeVisible();
    expect((await yak.waitForSent('POST', '/ask/threads', 2)).body.send_key).toBe(first.body.send_key);
    await expect(page.getByTestId('ask-sign')).toHaveCount(0);
});

test('the cross closes the view of a thread and leaves the thread alone', async ({ yak, page }) => {
    await yak.open('ask/thread');
    yak.serve('ask/home');
    await page.getByRole('link', { name: 'Close this view' }).click();
    await expect(page).toHaveURL('http://yak.test/');
    expect(yak.sent.filter((sent) => sent.method !== 'GET' && /^\/threads\/expnrt01\/(close|cancel|stop)/.test(sent.path))).toEqual([]);
});

test('the cross is there without Ask Yak, and the palette and the logo stay as they were', async ({ yak, page }) => {
    await yak.open('ask/thread', (props) => { delete props.hasAsk; });
    await expect(page.getByTestId('thread-view-close')).toBeVisible();
    await expect(page.getByTestId('app-brand')).toBeVisible();
    await expect(page.getByTestId('ask-yak')).toHaveCount(0);
    await page.keyboard.press('Control+j');
    await page.keyboard.press('Control+k');
    await expect(page.getByTestId('app-palette')).toHaveAttribute('placeholder', 'Search or run a command…');
    await expect(page.getByTestId('palette-conversation')).toHaveCount(0);
    await expect(page.getByTestId('ask-conversation')).toHaveCount(0);
});
