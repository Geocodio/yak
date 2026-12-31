import type { AskMessage } from '@/types/ask';
import { expect, test, type SavedPage, type Yak } from '../support/yak.ts';

/* Real work leaves the conversation as a thread, and its readers see only the text that the person saw. */

const started = { id: 'newone01', title: 'Fix the login redirect', url: '/threads/newone01', label: 'Working', tone: 'info', repo: 'acme/billing', isPrivate: false };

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

    expect((await yak.waitForSent('POST', '/ask/threads')).body).toMatchObject({ title: 'Fix the login redirect in billing', repo: 'acme/billing', mode: 'fix', message_id: null, description: 'Fix the login redirect in billing', has_seen_title: 0 });
    await expect(page.getByTestId('ask-peek')).toHaveText('Thread started');
    await page.getByTestId('ask-yak').click();
    await expect(page.locator('#ask-95').getByTestId('ask-thread')).toHaveAttribute('href', started.url);
});

test('an answer becomes a thread with the text the person chose', async ({ yak, page }) => {
    await yak.open('ask/home');
    startsThreads(yak);
    await page.keyboard.press('Control+j');
    await page.locator('article', { hasText: 'How long do we keep the logs?' }).getByTestId('ask-make-thread').click();
    await expect(page.getByTestId('ask-draft-readers')).toContainText('Your team reads this');
    await page.getByTestId('ask-draft-title').fill('Keep the logs for 60 days');
    await page.getByRole('checkbox', { name: 'Audit lines never expire.' }).click();
    await page.getByTestId('ask-draft-added').fill('Errors too, please.');
    await page.getByTestId('ask-draft-mode-fix').click();
    await page.getByTestId('ask-draft').getByTestId('start-visibility-private').click();
    await page.getByTestId('ask-draft-start').click();

    const { body } = await yak.waitForSent('POST', '/ask/threads');
    expect(body).toMatchObject({ title: 'Keep the logs for 60 days', repo: 'acme/app', mode: 'fix', visibility: 'private', pictures: [], has_seen_title: 1 });
    expect(body.description).toMatch(/^Keep the logs for 60 days\n\nErrors too, please\.\n\nWhat we know:/);
    expect(body.description).toContain('Errors stay 90 days.');
    expect(body.description).not.toContain('Audit lines never expire.');
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    await expect(page.getByTestId('ask-thread').filter({ hasText: 'Keep the logs for 60 days' })).toContainText('acme/billing · your team');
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

test('without a repository Start opens the list, and the pick lets it start by keyboard', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => { saved.answers!['/ask/messages'].setup.defaultRepository = null; });
    startsThreads(yak);
    await page.keyboard.press('Control+j');
    await page.locator('article', { hasText: 'How long do we keep the logs?' }).getByTestId('ask-make-thread').click();
    await expect(page.getByTestId('ask-draft-title')).toBeFocused();
    await page.getByTestId('ask-draft-start').click();
    await page.getByTestId('repo-search').fill('bill');
    await page.getByTestId('repo-search').press('Enter');
    await expect(page.getByRole('button', { name: 'Repository acme/billing' })).toBeVisible();
    await page.getByTestId('ask-draft-title').press('Control+Enter');
    expect((await yak.waitForSent('POST', '/ask/threads')).body).toMatchObject({ repo: 'acme/billing', visibility: 'team' });
});

test('Escape closes the list, then the form, then the conversation, and the form keeps its words', async ({ yak, page }) => {
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    const make = page.locator('article', { hasText: 'How long do we keep the logs?' }).getByTestId('ask-make-thread');
    await make.click();
    await page.getByTestId('ask-draft-added').fill('Half a wish');
    await page.getByRole('button', { name: 'Repository acme/app' }).click();
    await expect(page.getByTestId('repo-search')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('repo-search')).toHaveCount(0);
    await expect(page.getByTestId('ask-draft')).toBeVisible();
    await page.getByTestId('ask-draft-added').press('Escape');
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    await expect(page.locator('.ask-page')).toHaveAttribute('inert', '');
    await make.click();
    await expect(page.getByTestId('ask-draft-added')).toHaveValue('Half a wish');
    await page.getByTestId('ask-draft-close').click();
    await page.keyboard.press('Escape');
    await expect(page.locator('.ask-page')).not.toHaveAttribute('inert', '');
});

test('a form that did not start says why, keeps its words and starts with the same key', async ({ yak, page }) => {
    await yak.open('ask/home');
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    yak.answer('POST', '/ask/threads', async () => {
        await held;

        return { status: 422, json: { errors: { account: ['The Claude account is at its limit.'] } } };
    });
    await page.keyboard.press('Control+j');
    await page.locator('article', { hasText: 'How long do we keep the logs?' }).getByTestId('ask-make-thread').click();
    await page.getByTestId('ask-draft-added').fill('Keep this');
    await page.getByTestId('ask-draft-title').fill('Keep the logs for 60 days');
    await page.getByRole('checkbox', { name: 'Audit lines never expire.' }).click();
    await page.getByTestId('ask-draft-start').click();
    await expect(page.getByTestId('ask-draft-starting')).toContainText('Starting in acme/app');
    await expect(page.getByTestId('ask-draft-close')).toHaveCount(0);
    release();
    await expect(page.getByTestId('ask-draft-error')).toContainText('The Claude account is at its limit.');
    await expect(page.getByTestId('ask-draft-error').getByRole('link')).toHaveAttribute('href', '/settings/claude-accounts');
    await expect(page.getByTestId('ask-draft-start')).toBeInViewport();
    await expect(page.getByTestId('ask-draft-added')).toHaveValue('Keep this');
    await expect(page.getByTestId('ask-draft-title')).toHaveValue('Keep the logs for 60 days');
    await expect(page.getByRole('checkbox', { name: 'Audit lines never expire.' })).not.toBeChecked();
    startsThreads(yak);
    await page.getByTestId('ask-draft-start').click();
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    const [first, second] = yak.sentTo('POST', '/ask/threads');
    expect(second.body).toEqual(first.body);
    expect(second.body.title).toBe('Keep the logs for 60 days');
    expect(second.body.description).not.toContain('Audit lines');
});

test('a reload keeps the form of work that is not a thread yet, and what the person changed in it', async ({ yak, page }) => {
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-field').fill('fix the login redirect in billing for everybody');
    await page.getByTestId('ask-start-thread').click();
    await page.getByTestId('ask-draft-title').fill('Only the title may go');
    await page.getByTestId('ask-draft').getByTestId('start-visibility-private').click();
    yak.answer('POST', '/ask/threads', { status: 422, json: { errors: { repo: ['Pick a repository that you can open.'] } } });

    await page.reload();
    await page.getByTestId('ask-yak').click();
    await expect(page.getByTestId('ask-draft-title')).toHaveValue('Only the title may go');
    await page.getByTestId('ask-draft-start').click();
    await expect(page.getByTestId('ask-trouble')).toBeVisible();

    await page.reload();
    await page.getByTestId('ask-yak').click();
    startsThreads(yak);
    await page.getByTestId('ask-trouble').getByTestId('ask-again').click();
    await expect(page.locator('#ask-95')).toBeVisible();
    const tries = yak.sentTo('POST', '/ask/threads').map((sent) => sent.body);
    expect(tries).toHaveLength(2);
    expect(tries[1]).toMatchObject({ title: 'Only the title may go', visibility: 'private', send_key: tries[0].send_key });
    await page.reload();
    await page.getByTestId('ask-yak').click();
    await expect(page.getByTestId('ask-unsent')).toHaveCount(0);
});

test('Escape puts the form of new work away and keeps its words, also over a reload', async ({ yak, page }) => {
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-field').fill('fix the login redirect in billing for everybody');
    await page.getByTestId('ask-start-thread').click();
    await page.getByTestId('ask-draft-added').fill('With a long wish');
    await page.getByTestId('ask-draft-added').press('Escape');
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    await expect(page.getByTestId('ask-unsent')).toContainText('fix the login redirect in billing for everybody');
    await page.reload();
    await page.getByTestId('ask-yak').click();
    await page.getByTestId('ask-put-away').getByRole('button', { name: 'Go on' }).click();
    await expect(page.getByTestId('ask-draft-added')).toHaveValue('With a long wish');
    await page.getByTestId('ask-draft-close').click();
    await page.getByTestId('ask-put-away').getByRole('button', { name: 'Remove' }).click();
    await expect(page.getByTestId('ask-unsent')).toHaveCount(0);
});

test('trying again without a repository to start in brings the form back', async ({ yak, page }) => {
    await page.addInitScript(() => sessionStorage.setItem('yak:ask-unsent', JSON.stringify({ personId: 1, unsent: [{ key: 'b0c9a7a4-6a1e-4d0b-9f0e-2f4f5b1c7d10', kind: 'thread', text: 'fix the login redirect', page: null, status: 'failed', error: 'Try again.' }], drafts: {} })));
    await yak.open('ask/home', undefined, undefined, (saved) => { saved.answers!['/ask/messages'].setup.defaultRepository = null; });
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-trouble').getByTestId('ask-again').click();
    await expect(page.getByTestId('ask-draft-title')).toHaveValue('Fix the login redirect');
    await expect(page.getByRole('button', { name: 'Pick a repository' })).toBeEnabled();
    expect(yak.sentTo('POST', '/ask/threads')).toEqual([]);
});

test('an answer with sensitive data makes a private thread, and says why', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => saved.answers!['/ask/messages'].messages.forEach((message: AskMessage) => { message.sensitiveConnections = ['Billing']; }));
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-make-thread').last().click();
    const form = page.getByTestId('ask-draft');
    await expect(form.getByTestId('ask-draft-readers')).toHaveText('Only you read this, because the conversation read Billing');
    await expect(form.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
    await expect(form.getByTestId('start-visibility-team')).toBeDisabled();
});

const prepared = { title: 'Search the docs from the palette', description: 'Use full-text search.\n\nShow a snippet.', repo: 'acme/billing', kind: 'fix' as const, files: [] };

/** Yak prepared a thread with the last answer of the saved conversation. */
const preparing = (change: object = {}) => (saved: SavedPage): void => { Object.assign(saved.answers!['/ask/messages'].messages.at(-1), { threadDraft: { ...prepared, ...change } }); };

test('a thread that Yak prepared opens as a filled form, and one key starts it', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, preparing());
    startsThreads(yak);
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-draft')).toHaveCount(1);
    await expect(page.getByTestId('ask-draft-title')).toHaveValue(prepared.title);
    await expect(page.getByTestId('ask-draft-added')).toHaveValue(prepared.description);
    await expect(page.getByTestId('ask-draft-fact')).toHaveCount(0);
    await page.getByTestId('ask-draft-title').press('Control+Enter');

    expect((await yak.waitForSent('POST', '/ask/threads')).body).toMatchObject({ title: prepared.title, repo: 'acme/billing', mode: 'fix', visibility: 'team', description: `${prepared.title}\n\n${prepared.description}` });
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    await expect(page.getByTestId('ask-thread').last()).toContainText(prepared.title);
});

test('an earlier question opened from the palette stays in view beside a prepared form', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => {
        preparing()(saved);
        const messages: AskMessage[] = saved.answers!['/ask/messages'].messages;
        // Long enough that the earlier question and the form never fit together.
        messages.splice(-1, 0, ...Array.from({ length: 12 }, (_, index) => ({ ...messages[1], id: 60 + index, question: `Filler ${index}`, thread: null })));
        messages.forEach((message, index) => { message.id = index + 1; });
    });
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').fill('nightly export');
    await page.getByTestId('palette-asked-1').click();
    await expect(page.getByTestId('ask-draft')).toHaveCount(1);
    // The conversation stands still when two frames in a row show the same place.
    const log = page.getByRole('region', { name: 'Questions and answers' });
    await log.evaluate(async (element) => {
        for (let still = 0, top = -1; still < 10; still = element.scrollTop === top ? still + 1 : 0) {
            top = element.scrollTop;
            await new Promise((resolve) => requestAnimationFrame(resolve));
        }
    });
    await expect(page.locator('#ask-1')).toBeInViewport();
    await expect(page.getByTestId('ask-draft')).not.toBeInViewport();
});

test('a prepared thread without a repository asks for one, and a closed one stays closed with its words', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, preparing({ repo: null }));
    await page.keyboard.press('Control+j');
    await expect(page.getByRole('button', { name: 'Pick a repository' })).toBeVisible();
    await page.getByTestId('ask-draft-added').fill('My own words');
    await page.getByTestId('ask-draft-close').click();
    await page.keyboard.press('Escape');
    const reads = yak.sentTo('GET', '/ask/messages').length;
    await page.keyboard.press('Control+j');
    await yak.waitForSent('GET', '/ask/messages', reads + 1);
    await expect(page.getByTestId('ask-draft')).toHaveCount(0);
    await page.getByTestId('ask-make-thread').last().click();
    await expect(page.getByTestId('ask-draft-added')).toHaveValue('My own words');
});

test('a prepared thread that arrives while the person writes leaves the focus alone, and a newer one takes its place', async ({ yak, page }) => {
    await yak.open('ask/home');
    await expect.poll(() => yak.live.hasSubscriber('private-user.1')).toBe(true);
    await page.keyboard.press('Control+j');
    const messages: AskMessage[] = yak.answers['/ask/messages'].messages;
    const arrives = (id: number, title: string): void => {
        messages.push({ ...messages[1], id, thread: null, threadDraft: { ...prepared, title } });
        yak.live.send('private-user.1', 'ask.changed', { id, state: 'answered', activity: null, failure: null, isAccountProblem: false, retryAt: null });
    };
    await page.getByTestId('ask-field').fill('And another');
    arrives(97, 'First title');
    await expect(page.getByTestId('ask-draft-title')).toHaveValue('First title');
    await expect(page.getByTestId('ask-field')).toBeFocused();

    await page.getByTestId('ask-field').fill('');
    arrives(98, 'Better title');
    await expect(page.locator('#ask-98').getByTestId('ask-draft-title')).toBeFocused();
    await expect(page.getByTestId('ask-draft')).toHaveCount(1);
});

test('a person who can open no repository is told how to get one', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => Object.assign(saved.answers!['/ask/messages'].setup, { repositories: [], defaultRepository: null, isPrivateByDefault: true }));
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-make-thread').last().click();
    await expect(page.getByTestId('ask-draft-no-repository').getByRole('link', { name: 'Connect GitHub' })).toBeVisible();
    await expect(page.getByTestId('ask-draft-start')).toHaveCount(0);
    // GitHub answers only to a visit of the browser itself.
    const visit = page.waitForRequest(/\/github\/connect|\/settings\/github/);
    await page.getByTestId('ask-draft-no-repository').getByRole('link', { name: 'Connect GitHub' }).click();
    expect((await visit).isNavigationRequest()).toBe(true);
});

test('typing in a form further up does not move the conversation', async ({ yak, page }) => {
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    await page.getByTestId('ask-make-thread').last().click();
    const form = page.getByTestId('ask-draft');
    await expect.poll(() => form.evaluate((element) => element.getAnimations({ subtree: true }).filter((animation) => animation.playState === 'running').length)).toBe(0);
    await expect(page.getByTestId('ask-draft-start')).toBeInViewport();
    // Close to the end, but not at it: there a new answer scrolls along, and typing must not.
    const log = page.getByRole('region', { name: 'Questions and answers' });
    const top = await log.evaluate(async (element) => {
        element.scrollTop = element.scrollHeight - element.clientHeight - 40;
        await new Promise((resolve) => element.addEventListener('scroll', resolve, { once: true }));

        return element.scrollTop;
    });
    await page.getByTestId('ask-draft-added').evaluate((field: HTMLTextAreaElement) => field.focus({ preventScroll: true }));
    await page.keyboard.type('For longer');
    await expect(page.getByTestId('ask-draft-added')).toHaveValue('For longer');
    expect(await log.evaluate((element) => element.scrollTop)).toBe(top);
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
