import { expect, test } from '../support/yak.ts';
import { fromApp, openEmbedThread, runInApp, sentToApp } from './helpers.ts';

test.beforeEach(async ({ page }) => runInApp(page));

const outboxItem = (fields: object) => ({ key: 'k1', text: 'Also cover the export job', status: 'waiting', reason: null, createdAt: '2026-11-20T10:15:00Z', attachmentCount: 0, ...fields });

test('tells the app the thread is ready once it has loaded', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await expect.poll(() => sentToApp(page, 'ready')).toEqual([{ v: 1, type: 'ready', threadId: 'thread01', url: '/app/embed/threads/thread01', latestSequence: expect.any(Number), title: 'Add a retry to the import job' }]);
});

test('sends a link for a visit outside the embed pages and does not navigate', async ({ yak, page }) => {
    await openEmbedThread(yak, 'child');

    await page.getByTestId('child-parent-banner').getByRole('link').click();

    await expect.poll(() => sentToApp(page, 'link').then((all) => all.map(({ url }) => new URL(url).pathname))).toEqual(['/threads/parent01']);
    expect(new URL(page.url()).pathname).toBe('/app/embed/threads/thread01');
});

test('asks the app for the Files pane from a changed-file chip', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await page.getByTestId('thread-edits').locator('summary').click();
    await page.getByTestId('thread-edits-open-changes').click();

    await expect.poll(() => sentToApp(page, 'openPane')).toEqual([{ v: 1, type: 'openPane', pane: 'files', mode: 'changed', path: 'app/Jobs/ImportJob.php' }]);
});

test('sends threadChanged when a move lands on the new thread', async ({ yak, page }) => {
    await openEmbedThread(yak, 'stopped');
    yak.answer('POST', '/threads/thread01/move', () => {
        yak.props.thread.id = 'thread02';
    });

    await page.getByTestId('stop-move').click();
    await page.getByTestId('move-target').click();
    await page.getByTestId('move-confirm').click();

    await expect.poll(() => sentToApp(page, 'threadChanged')).toEqual([{ v: 1, type: 'threadChanged', threadId: 'thread02', previousThreadId: 'thread01' }]);
});

test('scrolls to the element a focus message names, marks it, and moves focus there', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    await expect(page.locator('#card-question')).toBeVisible();

    await fromApp(page, { v: 1, type: 'focus', fragment: 'card-question' });

    await expect(page.locator('#card-question')).toHaveAttribute('data-fragment-target', /.*/);
    await expect.poll(() => page.evaluate(() => document.getElementById('card-question')?.contains(document.activeElement))).toBe(true);
});

test('marks the target without taking focus from a field the person is typing in', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    await expect(page.locator('#card-question')).toBeVisible();
    // The field takes the cursor back whenever it is not in the card, so a page that moved it there shows.
    await page.evaluate(() => {
        const field = document.createElement('input');
        field.id = 'typing';
        document.body.appendChild(field);
        field.focus();
        setInterval(() => document.activeElement !== field && !document.getElementById('card-question')?.contains(document.activeElement) && field.focus(), 10);
    });

    await fromApp(page, { v: 1, type: 'focus', fragment: 'card-question' });

    await expect(page.locator('#card-question')).toHaveAttribute('data-fragment-target', /.*/);
    await expect(page.locator('#typing')).toBeFocused();
});

test('tells the app when the element a focus message names is not on the page', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await fromApp(page, { v: 1, type: 'focus', fragment: 'message-0000aaaa' });

    await expect.poll(() => sentToApp(page, 'focusMissed').then((all) => all.map(({ fragment }) => fragment))).toEqual(['message-0000aaaa']);
});

test('shows the app outbox as unsent rows and ignores unknown messages', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    const unsent = page.getByTestId('thread-message-unsent');

    await fromApp(page, { v: 1, type: 'somethingNew' });
    await fromApp(page, { v: 1, type: 'outbox', threadId: 'thread01', items: [outboxItem({})] });

    await expect(unsent).toContainText('Also cover the export job');
    await expect(page.getByTestId('thread-message-unsent-discard')).toBeVisible();

    await fromApp(page, { v: 1, type: 'outbox', threadId: 'thread01', items: [] });

    await expect(unsent).toHaveCount(0);
});

test('names the attachments of an unsent message without text and offers discard only where it is safe', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await fromApp(page, { v: 1, type: 'outbox', threadId: 'thread01', items: [outboxItem({ key: 'k2', text: '', status: 'sending', attachmentCount: 2 })] });

    await expect(page.getByTestId('thread-message-unsent')).toContainText('2 attachments');
    await expect(page.getByTestId('thread-message-unsent-discard')).toHaveCount(0);
});

test('does not show an outbox item twice when the server already queued it', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await fromApp(page, { v: 1, type: 'outbox', threadId: 'thread01', items: [outboxItem({ key: 'key-queued', text: 'Queued on the server' }), outboxItem({ key: 'k3', text: 'Not on the server yet' })] });

    await expect(page.getByTestId('thread-message-unsent')).toContainText('Not on the server yet');
    await expect(page.getByTestId('thread-message-unsent')).toHaveCount(1);
});

test('tells the app once when the session ends and a reload meets the 401', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    yak.answer('GET', '/app/embed/threads/thread01', { status: 401, json: { message: 'Unauthenticated.' } });

    await fromApp(page, { v: 1, type: 'refresh' });
    await expect.poll(() => sentToApp(page, 'auth')).toEqual([{ v: 1, type: 'auth', state: 'expired' }]);

    const reloads = yak.sentTo('GET', '/app/embed/threads/thread01').length;
    await fromApp(page, { v: 1, type: 'refresh' });
    await expect.poll(() => yak.sentTo('GET', '/app/embed/threads/thread01').length).toBeGreaterThan(reloads);
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));

    expect(await sentToApp(page, 'auth')).toHaveLength(1);
});

test('tells the app the session ended when the look for new events meets a 419 token mismatch', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    yak.answer('GET', '/threads/thread01/events', { status: 419, json: { message: 'CSRF token mismatch.' } });

    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));

    await expect.poll(() => yak.sentTo('GET', '/threads/thread01/events').length).toBeGreaterThan(0);
    await expect.poll(() => sentToApp(page, 'auth')).toEqual([{ v: 1, type: 'auth', state: 'expired' }]);
});

test('hands a message attachment download to the app, from the tile and from the chip', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await page.getByTestId('sent-attachments').getByRole('link').first().click();
    await page.locator('[data-attachment-ref]').first().click();

    await expect.poll(() => sentToApp(page, 'quickLook').then((all) => all.map(({ name }) => name))).toEqual(['archive.zip', 'archive.zip']);
    expect(new URL(page.url()).pathname).toBe('/app/embed/threads/thread01');
});

test('tells the app when a card was answered, even with a refresh during the post', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    let finishPost = (): void => {};
    const postHeld = new Promise<void>((resolve) => (finishPost = resolve));
    yak.answer('POST', '/threads/thread01/clarification-answers', async () => {
        await postHeld;
    });

    await page.getByTestId('question-scope').getByText('Small').click();
    await page.getByTestId('questions-submit').click();
    await yak.waitForSent('POST', '/threads/thread01/clarification-answers');
    await fromApp(page, { v: 1, type: 'refresh' });
    finishPost();

    await expect.poll(() => sentToApp(page, 'cardAnswered').then((all) => all.map(({ card, action, ok }) => ({ card, action, ok })))).toEqual([{ card: 'question', action: 'answer', ok: true }]);
});

for (const { name, status, isExpired } of [
    { name: 'fails on the server', status: 500, isExpired: false },
    { name: 'meets an ended session', status: 419, isExpired: true },
]) {
    test(`tells the app that an answer was not taken when it ${name}`, async ({ yak, page }) => {
        await openEmbedThread(yak, 'conversation');
        yak.answer('POST', '/threads/thread01/clarification-answers', { status, body: 'no' });

        await page.getByTestId('question-scope').getByText('Small').click();
        await page.getByTestId('questions-submit').click();

        await expect.poll(() => sentToApp(page, 'cardAnswered').then((all) => all.map(({ ok }) => ok))).toEqual([false]);
        await expect.poll(() => sentToApp(page, 'auth').then((all) => all.length)).toBe(isExpired ? 1 : 0);
        await expect(page.getByTestId('questions-error')).toBeVisible();
    });
}
