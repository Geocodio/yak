import type { Page } from 'playwright/test';
import { as, expect, jane, priya, test, type Yak } from '../support/yak.ts';
import { keptIn } from './helpers.ts';

const messages = '/threads/thread01/messages';
const drafts = '/threads/thread01/draft';

test.describe('sending', () => {
    test('sends the message with the picked model', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');

        await page.getByTestId('composer-model').click();
        await page.getByTestId('composer-model-opus').click();
        await expect(page.getByTestId('composer-model')).toContainText('Opus 5.5');
        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();

        const sent = await yak.waitForSent('POST', messages);
        expect(sent.body).toMatchObject({ message: 'Hello', model: 'opus' });
    });

    test('Enter sends the message, and Shift+Enter makes a new line and sends nothing', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        const input = page.getByTestId('thread-composer-input');

        await input.fill('first line');
        await input.press('Shift+Enter');
        await input.pressSequentially('second line');

        await expect(input).toHaveValue('first line\nsecond line');
        expect(yak.sentTo('POST', messages)).toEqual([]);

        await input.press('Enter');

        const sent = await yak.waitForSent('POST', messages);
        expect(sent.body).toMatchObject({ message: 'first line\nsecond line' });
    });

    test('the arrow keys take the focus to the effort they pick', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        await page.getByTestId('composer-model').click();
        await page.getByTestId('composer-model-effort-high').click();
        await page.keyboard.press('ArrowLeft');

        const medium = page.getByTestId('composer-model-effort-medium');
        await expect(medium).toHaveAttribute('aria-checked', 'true');
        await expect(medium).toBeFocused();
        await expect(medium).toHaveCSS('outline-style', 'solid');
    });

    test('picks a family, then pins an older version from the expanded family', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');

        await page.getByTestId('composer-model').click();
        await page.getByTestId('composer-model-opus').click();
        await page.getByTestId('composer-model').click();
        await page.getByTestId('composer-model-expand-sonnet').click();
        await expect(page.getByTestId('composer-model-claude-sonnet-5')).toBeVisible();
        await expect(page.getByTestId('composer-model-claude-opus-5')).toBeHidden();
        await page.getByTestId('composer-model-expand-opus').click();
        await expect(page.getByTestId('composer-model-claude-sonnet-5')).toBeHidden();
        await page.getByTestId('composer-model-claude-opus-5').click();

        await expect(page.getByTestId('composer-model')).toContainText('Opus 5');
        await expect(page.getByTestId('composer-model')).toContainText('pinned');
    });

    test('enables Send once there is text', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        await expect(page.getByTestId('thread-send')).toBeDisabled();

        await page.getByTestId('thread-composer-input').fill('Hello');

        await expect(page.getByTestId('thread-send')).toBeEnabled();
    });

    test('keeps the draft and shows the error for an overlong message', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');

        await page.getByTestId('thread-composer-input').fill('a'.repeat(20001));
        await page.getByTestId('thread-send').click();

        await expect(page.getByTestId('thread-composer-error')).toBeVisible();
        await expect(page.getByTestId('thread-composer-input')).toHaveValue('a'.repeat(20001));
        expect(yak.sentTo('POST', messages)).toEqual([]);
    });

    test('shows a refused message with its reason and puts the text back on Edit', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        yak.answer('POST', messages, { status: 409, json: { message: 'Your computer is working on this thread. Hand it back to Yak before sending a message.' } });

        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();

        await expect(page.getByTestId('thread-message-unsent')).toContainText('Hello');
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('Not sent. Your computer is working on this thread. Hand it back to Yak before sending a message.');
        await expect(page.getByTestId('thread-composer-input')).toHaveValue('');

        await page.getByTestId('thread-message-unsent-edit').click();

        await expect(page.getByTestId('thread-message-unsent')).toBeHidden();
        await expect(page.getByTestId('thread-composer-input')).toHaveValue('Hello');
    });

    test('sends a message again, once and with the same key, when the page closed before the server had it', async ({ yak, page }) => {
        await yak.open('thread/composer/waiting');
        yak.answer('POST', messages, () => new Promise(() => {}));
        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();
        const first = await yak.waitForSent('POST', messages);

        yak.answer('POST', messages, { json: { status: 'sent' } });
        await yak.open('home/start');
        const second = await yak.waitForSent('POST', messages, 2);
        expect(second.body).toEqual(first.body);
        expect(second.body.message).toBe('Hello');
        await expect.poll(() => keptIn(page)).toEqual([]);

        await yak.open('thread/composer/waiting');
        await expect(page.getByTestId('thread-composer-input')).toBeVisible();
        await expect(page.getByTestId('thread-message-unsent')).toBeHidden();
        expect(yak.sentTo('POST', messages)).toHaveLength(2);
    });

    test('sends the file of a kept message again with it', async ({ yak, page }) => {
        const parts = (body: string) => body.replaceAll(body.slice(0, body.indexOf('\r\n')), '--boundary');
        await yak.open('thread/composer/waiting');
        yak.answer('POST', messages, () => new Promise(() => {}));
        await page.getByTestId('attachment-input').setInputFiles({ name: 'trace.log', mimeType: 'text/plain', buffer: Buffer.from('Stack trace') });
        await page.getByTestId('thread-composer-input').pressSequentially('Look at this');
        await page.getByTestId('thread-send').click();
        const first = parts((await yak.waitForSent('POST', messages)).body);
        expect(first).toContain('filename="trace.log"');
        expect(first).toContain('Stack trace');

        yak.answer('POST', messages, { json: { status: 'sent' } });
        await yak.open('home/start');
        expect(parts((await yak.waitForSent('POST', messages, 2)).body)).toBe(first);
    });

    for (const status of [401, 419]) {
        test(`sends a message that met an ended session (${status}) from the next page, where the person is signed in again`, async ({ yak, page }) => {
            await yak.open('thread/composer/waiting');
            yak.answer('POST', messages, { status, json: { message: 'Unauthenticated.' } });
            await page.getByTestId('thread-composer-input').fill('Hello');
            await page.getByTestId('thread-send').click();
            await expect(page.getByTestId('thread-message-unsent-status')).toContainText('Your session expired.');
            const first = await yak.waitForSent('POST', messages);

            yak.answer('POST', messages, { json: { status: 'sent' } });
            await yak.open('home/start');
            expect((await yak.waitForSent('POST', messages, 2)).body).toEqual(first.body);
        });
    }

    test('opens on plain http, where the browser has no random ids to keep a message under', async ({ yak, page }) => {
        await page.addInitScript(() => Object.defineProperty(crypto, 'randomUUID', { value: undefined }));
        await yak.open('thread/composer/waiting');

        await expect(page.getByTestId('thread-composer-input')).toBeVisible();
    });

    test('shows a refused message again after a reload, and does not send it by itself', async ({ yak, page }) => {
        await yak.open('thread/composer/waiting');
        yak.answer('POST', messages, { status: 403, json: { message: 'This thread is closed.' } });
        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');

        await yak.open('thread/composer/waiting');
        await expect(page.getByTestId('thread-message-unsent')).toContainText('Hello');
        expect(yak.sentTo('POST', messages)).toHaveLength(1);
    });

    // The server remembers a send key for 8 days (RESULT_DAYS in SendKeys.php), so a message must be gone before that.
    test('keeps an unsent message for 7 days and no longer', async ({ yak, page }) => {
        const openAfter = (days: number) => yak.open('thread/composer/waiting', undefined, undefined, (saved) => {
            saved.savedAt = new Date(Date.parse(saved.savedAt) + days * 24 * 60 * 60 * 1000).toISOString();
        });
        await openAfter(0);
        yak.answer('POST', messages, { status: 403, json: { message: 'This thread is closed.' } });
        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');

        await openAfter(6.9);
        await expect(page.getByTestId('thread-message-unsent')).toContainText('Hello');
        expect(await keptIn(page)).toEqual(['Hello']);

        await openAfter(7.1);
        await expect.poll(() => keptIn(page)).toEqual([]);
        await expect(page.getByTestId('thread-message-unsent')).toHaveCount(0);
    });

    test('forgets unsent messages when the person logs out, and never sends them for somebody else', async ({ yak, page }) => {
        const leaveUnsent = async () => {
            await yak.open('thread/composer/waiting', as(jane));
            yak.answer('POST', messages, { status: 403, json: { message: 'This thread is closed.' } });
            await page.getByTestId('thread-composer-input').fill('Hello');
            await page.getByTestId('thread-send').click();
            await expect(page.getByTestId('thread-message-unsent')).toBeVisible();
        };

        await leaveUnsent();
        yak.serve('home/start');
        yak.answer('POST', '/logout', { status: 204 });
        await page.getByTestId('rail-user').click();
        await page.getByRole('menuitem', { name: 'Log out' }).click();
        await page.waitForURL('/');
        await yak.open('thread/composer/waiting', as(jane));
        await expect(page.getByTestId('thread-composer-input')).toBeVisible();
        await expect(page.getByTestId('thread-message-unsent')).toHaveCount(0);

        await leaveUnsent();
        await yak.open('thread/composer/waiting', as(priya));
        await expect(page.getByTestId('thread-composer-input')).toBeVisible();
        await expect(page.getByTestId('thread-message-unsent')).toHaveCount(0);
        await yak.open('thread/composer/waiting', as(jane));
        await expect(page.getByTestId('thread-composer-input')).toBeVisible();
        await expect(page.getByTestId('thread-message-unsent')).toHaveCount(0);
    });

    test('forgets unsent messages when the person logs out from the menu of a phone', async ({ yak, page }) => {
        await yak.open('thread/composer/waiting');
        yak.answer('POST', messages, { status: 403, json: { message: 'This thread is closed.' } });
        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();
        await expect(page.getByTestId('thread-message-unsent')).toBeVisible();
        await expect.poll(() => keptIn(page)).toEqual(['Hello']);

        await page.setViewportSize({ width: 390, height: 844 });
        await yak.open('shell/repositories');
        expect(await keptIn(page)).toEqual(['Hello']);
        yak.serve('home/start');
        yak.answer('POST', '/logout', { status: 204 });
        await page.getByTestId('mobile-nav-trigger').click();
        await page.getByTestId('mobile-nav-user').getByRole('button', { name: 'Log out' }).click();
        await page.waitForURL('/');
        expect(await keptIn(page)).toEqual([]);
    });

    test('never sends a waiting message as somebody else who signed in meanwhile', async ({ yak, page }) => {
        await yak.open('thread/composer/waiting', as(jane));
        yak.answer('POST', messages, { status: 503 });
        await page.getByTestId('thread-composer-input').fill('Hello');
        await page.getByTestId('thread-send').click();
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('Waiting for a connection.');

        // Priya signed in from another tab, so the next visit of this page brings her data.
        const reloaded = page.waitForEvent('load');
        as(priya)(yak.serve('home/start').props as Parameters<ReturnType<typeof as>>[0]);
        as(priya)(yak.serve('thread/composer/waiting').props as Parameters<ReturnType<typeof as>>[0]);
        await page.getByTestId('thread-view-close').click();
        await reloaded;
        await expect.poll(() => keptIn(page)).toEqual([]);

        const sentBefore = yak.sentTo('POST', messages).length;
        await page.clock.runFor(30_000);
        expect(yak.sentTo('POST', messages)).toHaveLength(sentBefore);
    });

    test('keeps the composer open on a thread that waits, and a sent message waits in the queued list', async ({ yak, page }) => {
        await yak.open('thread/composer/waiting');
        const input = page.getByTestId('thread-composer-input');
        await expect(input).toHaveAttribute('placeholder', 'Message Yak');
        await expect(page.getByTestId('thread-composer-hint')).toContainText('Yak reads it when its turn starts.');

        yak.answer('POST', messages, () => {
            yak.props.queuedMessages = [{ id: 1, text: 'Hello', mode: 'queue', source: 'thread', sourceLabel: null, authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00', canSteer: false, canSwitch: false, canRemove: true, canEditText: true, canRaise: false, attachments: [], author: null, position: 1 }];
        });
        await input.fill('Hello');
        await page.getByTestId('thread-send').click();

        await expect(page.getByTestId('thread-queued-messages')).toContainText('Hello');
    });
});

test.describe('where the composer is closed', () => {
    test('explains why a thread on a computer cannot take a message', async ({ yak, page }) => {
        await yak.open('thread/cards/teleport-on-computer');

        await expect(page.getByTestId('teleport-card')).toContainText('you cannot message Yak');
        await expect(page.getByTestId('thread-composer-input')).toHaveCount(0);
    });

    test('shows the closed card in place of the composer', async ({ yak, page }) => {
        await yak.open('thread/composer/closed');

        await expect(page.getByText('It was closed.')).toBeVisible();
        await expect(page.getByTestId('thread-composer-input')).toHaveCount(0);
    });

    test('keeps the composer under the closed card while a merged thread takes replies', async ({ yak, page }) => {
        await yak.open('thread/cards/pull-request-merged');

        await expect(page.getByTestId('thread-closed-reply-hint')).toBeVisible();
        await expect(page.getByTestId('thread-reopen')).toHaveCount(0);
        await expect(page.getByTestId('thread-composer-input')).toBeEnabled();
    });
});

test.describe('Stop', () => {
    test('is not there while Claude is idle', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        await expect(page.getByTestId('thread-send')).toBeVisible();

        await expect(page.getByTestId('thread-stop')).toHaveCount(0);
    });

    test('posts the stop and says whose work it would end', async ({ yak, page }) => {
        await yak.open('thread/composer/running');

        await page.getByTestId('thread-stop').hover();
        await expect(page.getByText("Stops Yak's work for Sam")).toBeVisible();
        await page.getByTestId('thread-stop').click();

        await yak.waitForSent('POST', '/threads/thread01/stop');
    });

    test('gives no hint in a thread with one person', async ({ yak, page }) => {
        await yak.open('thread/composer/running', (props) => {
            props.thread.sharedWorkStartedAt = null;
        });

        await page.getByTestId('thread-stop').hover();

        await expect(page.getByTestId('thread-stop')).toBeVisible();
        await expect(page.getByText("Stops Yak's")).toHaveCount(0);
    });
});

test.describe('a message while Yak works', () => {
    test('queues, and shows in the thread before the server answers', async ({ yak, page }) => {
        await yak.open('thread/composer/running');
        let answer = (): void => {};
        const answered = new Promise<void>((resolve) => { answer = resolve; });
        yak.answer('POST', messages, () => answered);

        await expect(page.getByTestId('thread-send')).toHaveText('Queue');
        await expect(page.getByTestId('composer-mode')).toHaveCount(0);
        await page.getByTestId('thread-composer-input').fill('Then update the docs');
        await page.getByTestId('thread-send').click();

        await expect(page.getByTestId('thread-conversation-scroller').getByTestId('queued-message-arriving')).toContainText('Then update the docs');
        expect((await yak.waitForSent('POST', messages)).body).toMatchObject({ message: 'Then update the docs', delivery: 'after_turn' });
        answer();
    });

    test('stays in a row of its own while a failed send is tried again', async ({ yak, page }) => {
        await yak.open('thread/composer/running');
        yak.expectedErrors = /503/;
        yak.answer('POST', messages, { status: 503, json: {} });
        await page.getByTestId('thread-composer-input').fill('Then update the docs');
        await page.getByTestId('thread-send').click();
        await expect(page.getByTestId('thread-message-unsent')).toHaveAttribute('data-status', 'waiting');

        yak.answer('POST', messages, () => new Promise<void>(() => {}));
        await page.clock.runFor(4000);
        await yak.waitForSent('POST', messages, 2);

        await expect(page.getByTestId('thread-message-unsent')).toHaveAttribute('data-status', 'sending');
        await expect(page.getByTestId('queued-message-arriving')).toHaveCount(0);
    });

    test('reaches the running turn at once when Yak waits for an answer', async ({ yak, page }) => {
        await yak.open('thread/questions/live');

        await page.getByTestId('thread-composer-input').fill('Use the laptop width');
        await page.getByTestId('thread-composer-input').press('Enter');

        const sent = await yak.waitForSent('POST', messages);
        expect(sent.body).toMatchObject({ message: 'Use the laptop width' });
        expect(sent.body.delivery).toBeUndefined();
        await expect(page.getByTestId('thread-queued-messages')).toHaveCount(0);
    });

    test('says Send while Yak is idle', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');

        await expect(page.getByTestId('thread-send')).toHaveText('Send');
    });
});

test.describe('the working bar', () => {
    test('says Yak is working and for how long, above the composer', async ({ yak, page }) => {
        await yak.open('thread/composer/running');

        // The page opens at the time it was saved; the clock counts from when the agent started, nineteen minutes earlier.
        await expect(page.getByTestId('thread-working-bar')).toHaveText(/^Yak is working · 19m \d{2}s$/);
    });

    test('is not there while Claude is idle', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        await expect(page.getByTestId('thread-send')).toBeVisible();

        await expect(page.getByTestId('thread-working-bar')).toHaveCount(0);
    });

    test('is not there while the turn only waits for an account', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-account');
        await expect(page.getByTestId('thread-stop')).toBeVisible();

        await expect(page.getByTestId('thread-working-bar')).toHaveCount(0);
    });
});

test.describe('the bar while the changes are saved', () => {
    test('turns into a warning after a minute', async ({ yak, page }) => {
        await yak.open('thread/composer/idle', (props) => {
            props.composer.savingSince = '2026-03-02T09:29:54Z';
        });

        await expect(page.getByTestId('thread-working-bar')).toHaveText(/^Saving the changes · \d+s$/);

        await page.clock.fastForward(4 * 60_000);
        await expect(page.getByTestId('thread-saving-slow-bar')).toHaveText('Changes not saved yet · 4m · Yak is busy, they are safe in the sandbox');
        await expect(page.getByTestId('thread-working-bar')).toHaveCount(0);
        await expect(page.getByTestId('thread-send')).toHaveText('Send');
    });

    test('shows the warning above the closed message box of a phone, and nothing in the first minute', async ({ yak, page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await yak.open('thread/composer/idle', (props) => {
            props.composer.savingSince = '2026-03-02T09:29:54Z';
        });

        await expect(page.getByTestId('thread-composer')).toHaveAttribute('data-collapsed', 'true');
        await expect(page.getByTestId('thread-working-bar')).toHaveCount(0);

        await page.clock.fastForward(4 * 60_000);
        await expect(page.getByTestId('thread-saving-slow-bar')).toBeVisible();
        await expect(page.getByTestId('thread-composer')).toHaveAttribute('data-collapsed', 'true');
    });

    test('says during the next turn that earlier changes are not saved', async ({ yak, page }) => {
        await yak.open('thread/composer/running', (props) => {
            props.composer.savingSince = '2026-03-02T09:20:00Z';
        });

        await expect(page.getByTestId('thread-working-bar')).toHaveText(/^Yak is working · 19m \d{2}s · earlier changes not saved yet$/);
    });

    test('leaves a failed push to its notice', async ({ yak, page }) => {
        await yak.open('thread/cards/push-failed', (props) => {
            props.composer.savingSince = '2026-03-02T09:20:00Z';
        });

        await expect(page.getByTestId('thread-notice')).toContainText('Commits not pushed to GitHub');
        await expect(page.getByTestId('thread-saving-slow-bar')).toHaveCount(0);
    });
});

test.describe('the slash menu', () => {
    test('opens on a leading slash, filters, moves with the arrows and completes with Tab', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        const input = page.getByTestId('thread-composer-input');

        await input.fill('/');
        const menu = page.getByTestId('thread-slash-menu');
        await expect(menu).toContainText('Skills');
        await expect(menu).toContainText('Commands');
        await expect(menu).toContainText('Yak');
        await expect(menu).toContainText('<topic>');

        await input.fill('/gri');
        await expect(menu.locator('[data-name="grilling"]')).toHaveAttribute('aria-selected', 'true');
        await expect(menu.locator('[data-name="regrill"]')).toBeVisible();
        await expect(menu.locator('[data-name="green-ci"]')).toHaveCount(0);

        await input.press('ArrowDown');
        await expect(menu.locator('[data-name="regrill"]')).toHaveAttribute('aria-selected', 'true');
        await input.press('Tab');

        await expect(input).toHaveValue('/regrill ');
        await expect(menu).toBeHidden();
    });

    test('closes on Escape, ignores a slash that is not at the start and explains an unknown name', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        const input = page.getByTestId('thread-composer-input');
        const menu = page.getByTestId('thread-slash-menu');

        await input.fill('/gr');
        await expect(menu).toBeVisible();
        await input.press('Escape');
        await expect(menu).toBeHidden();

        await input.fill('please /gr');
        await expect(menu).toBeHidden();

        await input.fill('/xyz');
        await expect(page.getByTestId('thread-slash-menu-empty')).toContainText('No command named /xyz. It will be sent as text.');
    });

    test('completes the name when a row is clicked', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');

        await page.getByTestId('thread-composer-input').fill('/');
        await page.locator('[data-name="green-ci"]').click();

        await expect(page.getByTestId('thread-composer-input')).toHaveValue('/green-ci ');
        await expect(page.getByTestId('thread-slash-menu')).toBeHidden();
    });
});

test.describe('the draft', () => {
    test('is saved on the server shortly after typing stops', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');

        await page.getByTestId('thread-composer-input').fill('Half a thought');
        await page.clock.fastForward(800);

        expect((await yak.waitForSent('PUT', drafts)).body).toEqual({ body: 'Half a thought' });
    });

    test('is cleared on the server after a send, also when only the start of the reply was saved', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        const input = page.getByTestId('thread-composer-input');

        await input.fill('Half a');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        await input.fill('Half a thought, finished');
        await page.getByTestId('thread-send').click();
        await yak.waitForSent('POST', messages);
        await page.clock.fastForward(800);

        await expect.poll(() => yak.sentTo('PUT', drafts).at(-1)?.body).toEqual({ body: '' });
        await expect(input).toHaveValue('');
    });

    test('opens with the reply started on another device', async ({ yak, page }) => {
        await yak.open('thread/composer/idle', (props) => {
            props.composer.draft = 'Typed on the phone';
        });

        await expect(page.getByTestId('thread-composer-input')).toHaveValue('Typed on the phone');
    });

    test('retries a save that failed until the server takes it', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        yak.answer('PUT', drafts, { status: 500 });

        await page.getByTestId('thread-composer-input').fill('Written offline');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);

        yak.answer('PUT', drafts, {});
        await page.clock.fastForward(2000);

        await expect.poll(() => yak.sentTo('PUT', drafts).length).toBeGreaterThanOrEqual(2);
        expect(yak.sentTo('PUT', drafts).at(-1)?.body).toEqual({ body: 'Written offline' });
    });

    test('brings back a reply the server never got after a reload, and saves it then', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        yak.answer('PUT', drafts, { status: 500 });

        await page.getByTestId('thread-composer-input').fill('Not saved yet');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        yak.answer('PUT', drafts, {});
        await page.reload();

        await expect(page.getByTestId('thread-composer-input')).toHaveValue('Not saved yet');
        await page.clock.fastForward(1000);
        await expect.poll(() => yak.sentTo('PUT', drafts).at(-1)?.body).toEqual({ body: 'Not saved yet' });
    });

    /** The browser drops its own copy of the text once the server has confirmed the save. */
    const draftIsConfirmed = (page: Page): Promise<void> => expect.poll(() => page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith('yak:thread-draft:')))).toEqual([]);

    /** Holds the next reload of the page back, with the draft as the server had it when the reload asked. */
    async function reloadThatReads(yak: Yak, draft: string): Promise<() => void> {
        let release = (): void => {};
        const released = new Promise<void>((resolve) => (release = resolve));
        yak.answer('GET', '/threads/thread01', async () => {
            await released;
            yak.props.composer.draft = draft;
            // Its meter shows that the page drew this answer.
            yak.props.composer.context = { tokens: 50000, input: 0, cacheRead: 50000, cacheCreation: 0 };
        });
        const reads = yak.sentTo('GET', '/threads/thread01').length;
        await yak.page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await yak.waitForSent('GET', '/threads/thread01', reads + 1);

        return release;
    }

    test('keeps the last words when a reload that began before they were saved answers late', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        const input = page.getByTestId('thread-composer-input');
        const release = await reloadThatReads(yak, 'At what point');

        await input.fill('At what point does Yak do this');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        await draftIsConfirmed(page);

        release();
        await expect(page.getByTestId('composer-context')).toBeVisible();

        await expect(input).toHaveValue('At what point does Yak do this');
    });

    test('takes a reply from another device that a later reload brings', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        const input = page.getByTestId('thread-composer-input');

        await input.fill('Typed here');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        await draftIsConfirmed(page);
        (await reloadThatReads(yak, 'Typed here, finished on the phone'))();

        await expect(input).toHaveValue('Typed here, finished on the phone');
    });

    test('says so when the draft has not saved for a while, and when it saves again', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        yak.answer('PUT', drafts, { status: 500 });
        const status = page.getByTestId('thread-composer-draft-status');
        const hint = page.getByTestId('thread-composer-hint');

        await page.getByTestId('thread-composer-input').fill('Written while the server is down');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        await expect(status).toBeHidden();
        await expect(hint).toBeVisible();

        await page.clock.fastForward(5000);
        await expect(status).toContainText('Draft not saved yet. Retrying…');
        await expect(hint).toBeHidden();

        // Coming back online retries at once.
        yak.answer('PUT', drafts, {});
        await page.evaluate(() => window.dispatchEvent(new Event('online')));
        await expect(status).toContainText('Draft saved');

        await page.clock.fastForward(2000);
        await expect(status).toBeHidden();
        await expect(hint).toBeVisible();
    });

    test('says the draft is kept on this device while the browser is offline', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        yak.answer('PUT', drafts, { status: 500 });
        await page.evaluate(() => {
            Object.defineProperty(navigator, 'onLine', { configurable: true, get: () => false });
            window.dispatchEvent(new Event('offline'));
        });

        await page.getByTestId('thread-composer-input').fill('On the train');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        await page.clock.fastForward(5000);

        await expect(page.getByTestId('thread-composer-draft-status')).toContainText('Offline. Your draft is kept on this device and saves when you reconnect.');
    });

    test('drops the warning when the unsaved text is deleted', async ({ yak, page }) => {
        await yak.open('thread/composer/idle');
        yak.answer('PUT', drafts, { status: 500 });
        const input = page.getByTestId('thread-composer-input');

        await input.fill('Never mind');
        await page.clock.fastForward(800);
        await yak.waitForSent('PUT', drafts);
        await page.clock.fastForward(5000);
        await expect(page.getByTestId('thread-composer-draft-status')).toBeVisible();

        await input.fill('');

        await expect(page.getByTestId('thread-composer-draft-status')).toBeHidden();
    });
});
