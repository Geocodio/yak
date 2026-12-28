import { expect, savedPage, test } from '../support/yak.ts';

const resumeAnswer = (yak: import('../support/yak.ts').Yak) => yak.answer('POST', '/threads/thread01/queue/resume', () => {
    const person = { id: 4, name: 'Jonas Lund', firstName: 'Jonas', initials: 'JL', avatarUrl: null, colour: 2 };
    yak.props.queue = { ...yak.props.queue, state: 'working', workingFor: { person, text: 'Show the full name on each card' }, pause: null, canResume: false };
});

test('shows who Claude works for and the next requests by name, with the account line', async ({ yak, page }) => {
    await yak.open('thread/families/queue-working');
    const [first, second] = yak.props.queuedMessages.map((message: { id: number }) => message.id);

    await expect(page.getByTestId('thread-queue-working')).toContainText('Working for');
    await expect(page.getByTestId('thread-queue-working')).toContainText('Priya');
    await expect(page.getByTestId('thread-queue-working')).toContainText('Add the export');
    await expect(page.getByTestId('thread-queued-messages')).toContainText(/Jonas.*Queued.*Sam.*Queued/);
    await expect(page.getByTestId('thread-queue-account')).toContainText("Runs on Priya's Claude account. Requests from everyone use it.");
    await expect(page.getByTestId(`queued-message-up-${first}`)).toHaveCount(0);
    await expect(page.getByTestId(`queued-message-up-${second}`)).toBeVisible();
});

test('moves a request up', async ({ yak, page }) => {
    await yak.open('thread/families/queue-working');
    const [first, second] = yak.props.queuedMessages.map((message: { id: number }) => message.id);

    await page.getByTestId(`queued-message-up-${second}`).click();
    const sent = await yak.waitForSent('PUT', '/threads/thread01/queue/order');
    expect(JSON.stringify(sent.body)).toBe(JSON.stringify({ ids: [second, first] }));
});

test('pauses with the name of the person who stopped it, and resumes for everyone', async ({ yak, page }) => {
    await yak.open('thread/families/queue-paused');

    await expect(page.getByTestId('thread-queue-paused')).toContainText('Paused by Priya');
    await expect(page.getByTestId('thread-queue-paused')).toContainText('2 requests waiting');
    await expect(page.getByTestId('thread-queue-working')).toHaveCount(0);
    resumeAnswer(yak);
    await page.getByTestId('thread-queue-resume').click();

    await yak.waitForSent('POST', '/threads/thread01/queue/resume');
    await expect(page.getByTestId('thread-queue-paused')).toHaveCount(0);
    await expect(page.getByTestId('thread-queue-working')).toContainText('Jonas');
});

test('shows a failed turn as a pause everyone can resume', async ({ yak, page }) => {
    await yak.open('thread/families/queue-failed');

    await expect(page.getByTestId('thread-queue-paused')).toContainText('Paused: the last turn failed');
    await expect(page.getByTestId('thread-queue-resume')).toBeVisible();
});

test('shows the handover line with how long the request waited', async ({ yak, page }) => {
    await yak.open('thread/families/queue-handover');

    await expect(page.getByTestId('thread-handover')).toContainText('Now working for Jonas');
    await expect(page.getByTestId('thread-handover')).toContainText('waited 3m in the queue');
    await expect(page.getByTestId('thread-queue-working')).toContainText('Jonas');
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('shows the handover line', async ({ yak, page }) => {
        await yak.open('thread/families/queue-handover');

        await expect(page.getByTestId('thread-handover')).toContainText('Now working for Jonas');
    });
});

test('shows a person alone neutral rows, no stored pause after a stop, and Resume', async ({ yak, page }) => {
    await yak.open('thread/families/queue-solo');

    await expect(page.getByTestId('thread-queued-messages')).toContainText('Then the docs');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('Queued');
    await expect(page.getByTestId('thread-queue-working')).toHaveCount(0);
    await expect(page.getByTestId('thread-queue-account')).toHaveCount(0);
    await expect(page.locator('[data-testid^="queued-message-up-"]')).toHaveCount(0);
});

test('shows a person alone the waiting request after a stop, and Resume starts it', async ({ yak, page }) => {
    await yak.open('thread/families/queue-solo-stopped');

    await expect(page.getByTestId('thread-queued-messages')).toContainText('Then the docs');
    await expect(page.getByTestId('thread-queue-paused')).toHaveCount(0);
    await expect(page.getByTestId('thread-queue-waiting')).toContainText('1 request waiting');
    yak.answer('POST', '/threads/thread01/queue/resume', () => {
        yak.props.queue = { ...yak.props.queue, state: 'working', canResume: false };
        yak.props.queuedMessages = [];
    });
    await page.getByTestId('thread-queue-resume').click();

    await yak.waitForSent('POST', '/threads/thread01/queue/resume');
    await expect(page.getByTestId('thread-queue-waiting')).toHaveCount(0);
});

test('resumes again after a second stop in the same visit', async ({ yak, page }) => {
    const [working, paused] = ['queue-working', 'queue-paused'].map((name) => savedPage(`thread/families/${name}`).props);
    const become = (state: typeof working) => {
        yak.props.queue = structuredClone(state.queue);
        yak.props.actions = structuredClone(state.actions);
        yak.props.composer.state = state.composer.state;
        yak.props.request = structuredClone(state.request);
    };
    yak.answer('POST', '/threads/thread01/stop', () => become(paused));
    yak.answer('POST', '/threads/thread01/queue/resume', () => become(working));
    await yak.open('thread/families/queue-working');

    for (const round of [1, 2]) {
        await page.getByTestId('thread-stop').click();
        await yak.waitForSent('POST', '/threads/thread01/stop', round);
        await expect(page.getByTestId('thread-queue-paused')).toContainText('Paused by Priya');
        await expect(page.getByTestId('thread-queue-resume')).toBeEnabled();
        await page.getByTestId('thread-queue-resume').click();
        await yak.waitForSent('POST', '/threads/thread01/queue/resume', round);
        await expect(page.getByTestId('thread-queue-paused')).toHaveCount(0);
        await expect(page.getByTestId('thread-queue-working')).toBeVisible();
    }
});

test('shows the sub-thread board once beside waiting messages', async ({ yak, page }) => {
    const [waiting] = savedPage('thread/families/queue-solo').props.queuedMessages;
    await yak.open('thread/families/board', (props) => {
        props.board!.anchorSequence = null;
        props.composer.state = 'working';
        props.queuedMessages = [waiting];
    });
    await expect(page.getByTestId('thread-board')).toHaveCount(1);

    await page.getByTestId('thread-composer-input').fill('Then the docs page');
    await page.getByTestId('thread-send').click();
    await yak.waitForSent('POST', '/threads/thread01/messages');
    await expect(page.getByTestId('queued-message-arriving')).toHaveCount(0);
    await expect(page.getByTestId('thread-queued-messages')).toHaveCount(1);
    await expect(page.getByTestId('thread-board')).toHaveCount(1);
});
