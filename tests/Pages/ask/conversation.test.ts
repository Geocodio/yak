import type { Locator } from 'playwright/test';
import type { AskMessage } from '@/types/ask';
import { expect, test, type SavedPage, type Yak } from '../support/yak.ts';

/* Ask Yak: the palette sends, the yak shows how it goes, and the conversation lies behind the page. */

const MESSAGES = '/ask/messages';
const messagesOf = (yak: Yak): AskMessage[] => yak.answers[MESSAGES].messages;
const editing = (change: (messages: AskMessage[]) => void) => (saved: SavedPage) => change(saved.answers?.[MESSAGES].messages);
const open = (yak: Yak, change: (messages: AskMessage[]) => void = () => undefined, name: 'ask/home' | 'ask/thread' = 'ask/home') => yak.open(name, undefined, undefined, editing(change));

function question(text: string, change: Partial<AskMessage> = {}): AskMessage {
    return { id: 90, state: 'waiting', activity: null, failure: null, isAccountProblem: false, retryAt: null, question: text, answer: null, answerHtml: null, isNew: false, seconds: null, thread: null, pictures: [], attachments: [], pagePath: '/', pageTitle: 'Threads', pageRepository: null, threadDraft: null, sensitiveConnections: [], askedAt: '2026-03-02T09:30:00Z', ...change };
}

/** The server keeps each question it takes. */
function takesQuestions(yak: Yak): void {
    let id = 90;
    yak.answer('POST', MESSAGES, (sent) => {
        const message = question(sent.body.question, { id: id++ });
        messagesOf(yak).push(message);

        return { status: 201, json: { message } };
    });
}

function answers(yak: Yak, id: number, change: Partial<AskMessage>): void {
    const message = messagesOf(yak).find((other) => other.id === id) as AskMessage;
    Object.assign(message, { state: 'answered', isNew: true, seconds: 2.1, activity: null }, change);
    yak.live.send('private-user.1', 'ask.changed', { id, state: message.state, activity: null, failure: message.failure, isAccountProblem: message.isAccountProblem, retryAt: null });
}

async function askFromPalette(yak: Yak, text: string, key = 'Enter'): Promise<void> {
    await yak.page.keyboard.press('Control+k');
    await yak.page.getByTestId('app-palette').fill(text);
    await yak.page.getByTestId('app-palette').press(key);
}

test('a question from the palette leaves the person on the page, and the answer waits one click away', async ({ yak, page }) => {
    await open(yak);
    takesQuestions(yak);
    await askFromPalette(yak, 'Why does the login redirect twice?');

    await expect(page.getByTestId('app-palette')).toHaveCount(0);
    expect((await yak.waitForSent('POST', MESSAGES)).body).toMatchObject({ question: 'Why does the login redirect twice?', page_path: '/' });
    const animal = page.getByTestId('ask-yak');
    await expect(animal).toHaveAttribute('data-mood', 'working');
    await expect(page.getByTestId('ask-conversation')).toHaveCount(0);

    // The person goes on with another page.
    yak.serve('ask/claude-accounts');
    await page.getByTestId('rail-settings').click();
    await page.getByRole('link', { name: 'Claude accounts' }).first().click();
    await expect(page.getByTestId('conversation-account')).toBeVisible();
    await expect(animal).toHaveAttribute('data-mood', 'working');

    answers(yak, 90, { answer: 'Two rules match. The first one wins.', answerHtml: '<p>Two rules match. The first one wins.</p>' });
    await expect(page.getByTestId('ask-sign')).toHaveText('1');
    await expect(page.getByTestId('ask-peek')).toHaveText('Two rules match.');

    await animal.click();
    await expect(page.locator('#ask-90')).toBeInViewport();
    await expect(page.locator('#ask-90')).toContainText('The first one wins.');
    expect((await yak.waitForSent('POST', '/ask/seen')).body).toEqual({ up_to: 90 });
    await expect(page.getByTestId('ask-sign')).toHaveCount(0);
});

test('Cmd+Enter asks and opens the conversation, where the answer grows as Claude writes', async ({ yak, page }) => {
    await open(yak);
    takesQuestions(yak);
    await askFromPalette(yak, 'What is new?', 'Control+Enter');

    await expect(page.locator('#ask-90')).toContainText('Starting');
    Object.assign(messagesOf(yak).at(-1) as AskMessage, { state: 'running', activity: 'Reading a thread' });
    yak.live.send('private-user.1', 'ask.changed', { id: 90, state: 'running', activity: 'Reading a thread', failure: null, isAccountProblem: false, retryAt: null });
    await expect(page.locator('#ask-90')).toContainText('Reading a thread');
    yak.live.send('private-user.1', 'ask.grew', { id: 90, offset: 0, text: 'Three 🐃 ' });
    yak.live.send('private-user.1', 'ask.grew', { id: 90, offset: 8, text: 'pull requests' });
    await expect(page.locator('#ask-90')).toContainText('Three 🐃 pull requests');
});

test('a question stands on the right and its answer on the left, beside a yak that moves only while it works', async ({ yak, page }) => {
    await open(yak, (messages) => messages.push(question('What is new?', { state: 'running' })));
    await expect.poll(() => yak.live.hasSubscriber('private-user.1')).toBe(true);
    await page.getByTestId('ask-yak').click();
    const exchange = page.locator('#ask-90');
    const log = (await exchange.boundingBox())!;
    const bubble = (await exchange.getByRole('heading').boundingBox())!;
    expect(bubble.x).toBeGreaterThan(log.x + log.width / 2);
    expect(bubble.x + bubble.width).toBeCloseTo(log.x + log.width, 0);

    // The dots between the horns: they have a size only while Yak works.
    const dotSize = (within: Locator) => within.getByTestId('yak-head').evaluate((head) => Math.max(...[...head.querySelectorAll('circle')].slice(-3).map((dot) => Number(dot.getAttribute('r')))));
    await expect.poll(() => dotSize(page.getByTestId('ask-yak'))).toBeGreaterThan(2);
    await expect.poll(() => dotSize(exchange)).toBeGreaterThan(2);

    answers(yak, 90, { answer: 'Nothing.', answerHtml: '<p>Nothing.</p>' });
    await expect(exchange).toContainText('Nothing.');
    expect((await exchange.getByTestId('yak-head').boundingBox())!.x).toBeCloseTo(log.x, 0);
    await expect.poll(() => dotSize(exchange)).toBeLessThan(0.1);
    await expect.poll(() => dotSize(page.getByTestId('ask-yak'))).toBeLessThan(0.1);
});

test('a diagram in an answer stays text while Yak writes, and is drawn when the answer is complete', async ({ yak, page }) => {
    const block = '<pre><code class="language-mermaid">flowchart LR\n    A --&gt; B\n</code></pre>';
    await open(yak, (messages) => messages.push(question('How does it run?', { state: 'running' }), question('And the import?', { id: 91 })));
    await expect.poll(() => yak.live.hasSubscriber('private-user.1')).toBe(true);
    await page.getByTestId('ask-yak').click();
    yak.live.send('private-user.1', 'ask.grew', { id: 90, offset: 0, text: '```mermaid\nflowchart LR\n    A --> B\n' });
    await expect(page.locator('#ask-90 pre')).toContainText('flowchart LR');

    // Diagrams are drawn one after the other, so one of the unfinished answer would be there before this one.
    answers(yak, 91, { answer: 'x', answerHtml: block.replace('B', 'C') });
    await expect(page.locator('#ask-91').getByTestId('diagram')).toBeVisible();
    await expect(page.locator('#ask-90').getByTestId('diagram')).toHaveCount(0);

    answers(yak, 90, { answer: 'x', answerHtml: block });
    await expect(page.locator('#ask-90').getByTestId('diagram')).toBeVisible();
});

test('the page drops for the conversation, cannot be used while it is down, and comes back with Escape', async ({ yak, page }) => {
    await open(yak);
    await page.keyboard.press('Control+j');
    const field = page.getByTestId('ask-field');
    await expect(field).toBeFocused();
    await expect(page.locator('.ask-page')).toHaveAttribute('inert', '');
    await expect.poll(async () => (await page.getByTestId('app-shell').boundingBox())?.y ?? 0).toBeGreaterThan(600);

    // Text typed before closing halfway is still there.
    await field.fill('Half an idea');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Control+j');
    await expect(field).toHaveValue('Half an idea');
    await page.getByTestId('ask-back').click();
    await page.clock.runFor(1000);
    await expect(page.getByTestId('ask-conversation')).toHaveCount(0);
    await expect.poll(async () => (await page.getByTestId('app-shell').boundingBox())?.y).toBe(0);
    await page.getByTestId('rail-settings').click();
});

test('keys of the page do nothing while the conversation covers it', async ({ yak, page }) => {
    await open(yak);
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-back').focus();
    await page.keyboard.press('?');
    await page.keyboard.press('[');
    await expect(page.getByTestId('ask-conversation')).toBeVisible();
    await expect(page.getByTestId('shortcuts-dialog')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.locator('.ask-page')).not.toHaveAttribute('inert', '');
    await page.keyboard.press('?');
    await expect(page.getByTestId('shortcuts-dialog')).toBeVisible();
});

test('without a Claude account a link leads to the accounts, and the visit closes the conversation', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => { saved.answers![MESSAGES].setup.accountName = null; });
    yak.serve('ask/claude-accounts');
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-account').click();
    await expect(page.getByTestId('conversation-account')).toBeVisible();
    await page.clock.runFor(1000);
    await expect(page.getByTestId('ask-conversation')).toHaveCount(0);
});

test('the first visit explains itself, in the palette and in the conversation', async ({ yak, page }) => {
    await yak.open('ask/first-time');
    await page.keyboard.press('Control+k');
    await expect(page.getByTestId('palette-ask-tip')).toBeVisible();
    await page.getByTestId('palette-conversation').click();
    await expect(page.getByTestId('ask-first-time')).toContainText('Ask something small.');
    await expect(page.getByTestId('ask-account')).toHaveCount(0);
    await expect(page.getByTestId('ask-field')).toBeFocused();
});

test('the conversation says that it loads, that it did not load, and loads again', async ({ yak, page }) => {
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    yak.answer('GET', MESSAGES, async () => {
        await held;

        return { status: 422, json: {} };
    });
    await open(yak);
    // The live connection and the opening each ask for a read. During the held read, the two become one read after it.
    await expect.poll(() => yak.live.hasSubscriber('private-user.1')).toBe(true);
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-loading')).toBeVisible();
    release();
    await expect(page.getByTestId('ask-load-failed')).toBeVisible();
    await yak.waitForSent('GET', MESSAGES, 2);
    yak.answer('GET', MESSAGES, () => ({ json: yak.answers[MESSAGES] }));
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByTestId('ask-exchange')).toHaveCount(4);
});

test('a slow answer says so, and the person can stop it', async ({ yak, page }) => {
    await open(yak, (messages) => messages.push(question('Slow one?', { state: 'running', activity: 'Reading a file' })));
    yak.answer('POST', '/ask/messages/90/stop', () => {
        Object.assign(messagesOf(yak).at(-1) as AskMessage, { state: 'stopped' });

        return { status: 204 };
    });
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-working')).toContainText('Reading a file');
    await page.clock.fastForward(16_000);
    await expect(page.getByTestId('ask-working')).toContainText('This is slower than usual.');
    await page.getByTestId('ask-stop').click();
    await expect(page.locator('#ask-90')).toContainText('Stopped.');
    await expect(page.getByTestId('ask-yak')).toHaveAttribute('data-mood', '');
});

for (const [name, change, hasAccountLink] of [
    ['an account at its limit', { failure: 'The Claude account of this conversation is at its limit.', isAccountProblem: true, retryAt: '2026-03-02T14:00:00Z' }, true],
    ['an expired token', { failure: 'Claude refused the account of this conversation. Its token may have expired.', isAccountProblem: true }, true],
    ['an answer that broke', { failure: 'Something went wrong before the answer was ready. Ask again.' }, false],
] as const) {
    test(`${name} shows a red sign and keeps the question`, async ({ yak, page }) => {
        await open(yak, (messages) => messages.push(question('Who broke it?', { state: 'failed', isNew: true, ...change })));
        await expect(page.getByTestId('ask-sign')).toHaveText('!');
        await expect(page.getByTestId('ask-yak')).toHaveAccessibleName(/A question needs a look/);
        await page.getByTestId('ask-yak').click();
        const trouble = page.locator('#ask-90').getByTestId('ask-trouble');
        await expect(trouble).toContainText(change.failure);
        await expect(trouble.getByRole('link', { name: 'Pick another account' })).toHaveCount(hasAccountLink ? 1 : 0);

        yak.answer('POST', MESSAGES, (sent) => {
            const message = question(sent.body.question, { id: 91 });
            messagesOf(yak).splice(-1, 1, message);

            return { status: 201, json: { message } };
        });
        await trouble.getByTestId('ask-again').click();
        expect((await yak.waitForSent('POST', MESSAGES)).body).toMatchObject({ question: 'Who broke it?', instead_of: 90 });
        await expect(page.locator('#ask-90')).toHaveCount(0);
        await expect(page.locator('#ask-91')).toBeVisible();
    });
}

test('several questions at once wait for each other', async ({ yak, page }) => {
    await open(yak);
    takesQuestions(yak);
    await askFromPalette(yak, 'What is first?');
    await askFromPalette(yak, 'What is second?', 'Control+Enter');
    await expect(page.locator('#ask-90')).toContainText('Starting');
    await expect(page.locator('#ask-91')).toContainText('Waiting for the question before this one');
});

test('a question asked offline waits and goes out when the connection is back', async ({ yak, page, context }) => {
    await open(yak);
    let isAway = true;
    await page.route('**/ask/messages', (route) => (isAway ? route.abort('internetdisconnected') : route.fallback()));
    await context.setOffline(true);
    await expect(page.getByTestId('ask-yak')).toHaveAttribute('data-mood', 'offline');
    await askFromPalette(yak, 'Does this wait?', 'Control+Enter');
    await expect(page.getByTestId('ask-offline')).toBeVisible();
    await expect(page.getByTestId('ask-unsent')).toContainText('Waiting for your connection');
    takesQuestions(yak);
    isAway = false;
    await context.setOffline(false);
    await expect(page.locator('#ask-90')).toContainText('Does this wait?');
    await expect(page.getByTestId('ask-unsent')).toHaveCount(0);
    expect(yak.sentTo('POST', MESSAGES)).toHaveLength(1);
});

test('a read that began before a question was stored does not take it away again', async ({ yak, page }) => {
    await open(yak);
    takesQuestions(yak);
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-exchange')).toHaveCount(4);
    const old = structuredClone(yak.answers[MESSAGES]);
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    let count = 0;
    // The first read answers with the old list, and the one after it never comes, so only the first can change the page.
    yak.answer('GET', MESSAGES, async () => {
        await (++count === 1 ? held : new Promise(() => undefined));

        return { json: old };
    });
    const reads = yak.sentTo('GET', MESSAGES).length;
    yak.live.send('private-user.1', 'ask.changed', { id: 1, state: 'answered', activity: null, failure: null, isAccountProblem: false, retryAt: null });
    await yak.waitForSent('GET', MESSAGES, reads + 1);
    await page.getByTestId('ask-field').fill('Was this kept?');
    await page.getByTestId('ask-field').press('Enter');
    await expect(page.locator('#ask-90')).toBeVisible();
    release();
    await yak.waitForSent('GET', MESSAGES, reads + 2);
    await expect(page.locator('#ask-90')).toBeVisible();
});

test('a read that began before a live change does not take the change back', async ({ yak, page }) => {
    await open(yak, (messages) => messages.push(question('What is new?')));
    await expect.poll(() => yak.live.hasSubscriber('private-user.1')).toBe(true);
    await page.keyboard.press('Control+j');
    await expect(page.locator('#ask-90')).toContainText('Starting');
    const old = structuredClone(yak.answers[MESSAGES]);
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    let count = 0;
    // The first read answers with the old state, and the one after it never comes, so only the first can change the page.
    yak.answer('GET', MESSAGES, async () => {
        await (++count === 1 ? held : new Promise(() => undefined));

        return { json: old };
    });
    // An event about a finished question makes the page read.
    yak.live.send('private-user.1', 'ask.changed', { id: 1, state: 'answered', activity: null, failure: null, isAccountProblem: false, retryAt: null });
    await expect.poll(() => count).toBe(1);
    yak.live.send('private-user.1', 'ask.changed', { id: 90, state: 'running', activity: 'Reading a thread', failure: null, isAccountProblem: false, retryAt: null });
    await expect(page.locator('#ask-90')).toContainText('Reading a thread');
    release();
    await expect.poll(() => count).toBe(2);
    await expect(page.locator('#ask-90')).toContainText('Reading a thread');
});

test('a question that waits is not sent for somebody else who logs in beside this page', async ({ yak, page }) => {
    await open(yak);
    let isAway = true;
    let loggedIn = '1';
    const taken: string[] = [];
    // As the real server: a request that does not say whose page it comes from is taken for the person who is logged in.
    const isRefused = (headers: Record<string, string>): boolean => (headers['x-ask-person'] ?? loggedIn) !== loggedIn;
    await page.route('**/ask/messages', (route) => (isAway ? route.abort('internetdisconnected') : route.fallback()));
    yak.answer('GET', MESSAGES, (_sent, headers) => (isRefused(headers) ? { status: 409, json: {} } : { json: yak.answers[MESSAGES] }));
    yak.answer('POST', MESSAGES, (sent, headers) => {
        if (isRefused(headers)) {
            return { status: 409, json: {} };
        }
        taken.push(sent.body.question);

        return { status: 201, json: { message: question(sent.body.question) } };
    });
    await askFromPalette(yak, 'What is my private question?', 'Control+Enter');
    await expect(page.getByTestId('ask-unsent')).toContainText('Waiting for your connection');
    loggedIn = '2';
    isAway = false;
    await page.clock.runFor(31_000);
    await askFromPalette(yak, 'And this one?', 'Control+Enter');
    await expect(page.getByTestId('ask-unsent').last()).toContainText('Somebody else is logged in here now.');
    expect(taken).toEqual([]);
});

test('a failed question that is tried again offline is still replaced when it goes out', async ({ yak, page }) => {
    await open(yak, (messages) => messages.push(question('Who broke it?', { state: 'failed', failure: 'Something went wrong.' })));
    let isAway = true;
    await page.route('**/ask/messages', (route) => (isAway && route.request().method() === 'POST' ? route.abort('internetdisconnected') : route.fallback()));
    yak.answer('POST', MESSAGES, (sent) => {
        const message = question(sent.body.question, { id: 91 });
        messagesOf(yak).splice(-1, 1, message);

        return { status: 201, json: { message } };
    });
    await page.keyboard.press('Control+j');
    await page.locator('#ask-90').getByTestId('ask-again').click();
    await expect(page.getByTestId('ask-unsent')).toContainText('Waiting for your connection');
    isAway = false;
    await page.clock.runFor(16_000);
    await expect(page.locator('#ask-91')).toBeVisible();
    await expect(page.locator('#ask-90')).toHaveCount(0);
    expect((await yak.waitForSent('POST', MESSAGES)).body).toMatchObject({ instead_of: 90 });
});

test('a question whose answer got lost is sent again with the same key and shows once, also beside an older one with the same words', async ({ yak, page }) => {
    await open(yak, (messages) => messages.push(question('Does this wait?', { id: 80, state: 'answered', answer: 'An older answer.', answerHtml: '<p>An older answer.</p>' })));
    let isLost = true;
    const known = new Map<string, AskMessage>();
    yak.answer('POST', MESSAGES, (sent) => {
        const message = known.get(sent.body.send_key) ?? question(sent.body.question);

        if (!known.has(sent.body.send_key)) {
            known.set(sent.body.send_key, message);
            messagesOf(yak).push(message);
        }

        return { status: 201, json: { message } };
    });
    await page.route('**/ask/messages', async (route) => {
        if (route.request().method() === 'POST' && isLost) {
            isLost = false;
            await yak.handle(Object.assign(Object.create(route), { request: () => route.request(), fulfill: () => route.abort('connectionreset') }));
        } else {
            await route.fallback();
        }
    });
    await askFromPalette(yak, 'Does this wait?', 'Control+Enter');
    await expect(page.getByTestId('ask-unsent')).toContainText('Waiting for your connection');
    await page.clock.fastForward(16_000);
    await expect(page.getByTestId('ask-unsent')).toHaveCount(0);
    await expect(page.locator('article', { hasText: 'Does this wait?' })).toHaveCount(2);
    const [first, second] = yak.sentTo('POST', MESSAGES);
    expect(second.body.send_key).toBe(first.body.send_key);
    expect(known.size).toBe(1);
});

test('a question that the server refuses stays, with the reason', async ({ yak, page }) => {
    await open(yak);
    yak.answer('POST', MESSAGES, { status: 422, json: { errors: { question: ['The question is too long.'] } } });
    await askFromPalette(yak, 'Too long?');
    await expect(page.getByTestId('ask-yak')).toHaveAttribute('data-mood', 'bad');
    await page.getByTestId('ask-yak').click();
    await expect(page.getByTestId('ask-unsent')).toContainText('The question is too long.');
});

test('the person can ask without the page', async ({ yak, page }) => {
    await open(yak);
    takesQuestions(yak);
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-sees-off').click();
    await page.getByTestId('ask-field').fill('Something else?');
    await page.getByTestId('ask-field').press('Enter');
    expect((await yak.waitForSent('POST', MESSAGES)).body).toMatchObject({ page_path: null, page_title: null });
});

test('the ridges pass by only while Yak thinks', async ({ yak, page }) => {
    await open(yak, (messages) => messages.push(question('What is new?', { state: 'running' })));
    await expect.poll(() => yak.live.hasSubscriber('private-user.1')).toBe(true);
    await page.getByTestId('ask-yak').click();
    await expect(page.getByTestId('ask-land')).toHaveAttribute('data-moving', 'true');

    answers(yak, 90, { answer: 'Nothing.', answerHtml: '<p>Nothing.</p>' });

    await expect(page.getByTestId('ask-land')).toHaveAttribute('data-moving', 'false');
});

test('with reduced motion nothing moves, and the moods still show', async ({ yak, page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await open(yak, (messages) => messages.push(question('Working?', { state: 'running' })));
    await expect(page.getByTestId('ask-yak')).toHaveAttribute('data-mood', 'working');
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-working')).toBeVisible();
    await expect(page.getByTestId('ask-land')).toBeVisible();
    await expect(page.getByTestId('ask-land')).not.toHaveAttribute('data-moving', 'true');
    expect(await page.evaluate(() => document.getAnimations().filter((animation) => (animation.effect as KeyframeEffect).target?.closest('.ask-stage') && animation.effect?.getComputedTiming().duration !== 0 && Number(animation.effect?.getComputedTiming().duration) > 1).map((animation) => (animation.effect as KeyframeEffect).target?.className.toString()))).toEqual([]);
    await page.keyboard.press('Escape');
    await page.clock.runFor(50);
    await expect(page.getByTestId('ask-conversation')).toHaveCount(0);
});

test('between two breezes the yak asks for no frame', async ({ yak, page }) => {
    await page.addInitScript(() => {
        // Counts only what the yak asks for; other parts of a page have clocks of their own.
        (window as unknown as { yakFrames: number }).yakFrames = 0;
        const observer = new MutationObserver((changes) => {
            (window as unknown as { yakFrames: number }).yakFrames += changes.filter((change) => (change.target as Element).closest?.('[data-testid="ask-yak"] svg')).length;
        });
        addEventListener('DOMContentLoaded', () => observer.observe(document.documentElement, { subtree: true, attributes: true, childList: true }));
    });
    await open(yak);
    await expect(page.getByTestId('ask-yak')).toBeVisible();
    const drawings = () => page.evaluate(() => (window as unknown as { yakFrames: number }).yakFrames);
    // The first drawing comes to rest, and then the yak stands still until its breeze.
    await page.clock.runFor(3_000);
    const atRest = await drawings();
    await page.clock.runFor(1_500);
    expect(await drawings()).toBe(atRest);
    // The breeze does come: 6 to 13 seconds after the last one.
    await page.clock.runFor(12_000);
    expect(await drawings()).toBeGreaterThan(atRest);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 760 }, isMobile: true, hasTouch: true });

    test('the yak sits in the middle of the bar and opens the conversation', async ({ yak, page }) => {
        await open(yak, (messages) => { messages[2].isNew = true; });
        const box = await page.getByTestId('mobile-tab-bar').getByTestId('ask-yak').boundingBox();
        expect(Math.abs((box?.x ?? 0) + (box?.width ?? 0) / 2 - 375 / 2)).toBeLessThan(3);
        await expect(page.getByTestId('ask-yak')).toHaveCount(1);
        await page.getByTestId('ask-yak').tap();
        await expect(page.getByTestId('ask-conversation')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(375);
    });

    test('in a thread the yak sits at the top right, and there is no cross', async ({ yak, page }) => {
        await open(yak, undefined, 'ask/thread');
        await expect(page.getByTestId('thread-header').getByTestId('ask-yak')).toBeVisible();
        await expect(page.getByTestId('ask-yak')).toHaveCount(1);
        await expect(page.getByTestId('thread-view-close')).toHaveCount(0);
    });
});
