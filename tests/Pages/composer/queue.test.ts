import { expect, test, type Yak } from '../support/yak.ts';

type Props = Yak['props'];
type Row = Props['queuedMessages'][number];

/** Another message waiting for the next turn, as the server describes one. */
const waiting = (id: number, text: string, change: Partial<Row> = {}): Row => ({
    id, text, mode: 'queue', source: 'thread', sourceLabel: null, authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00',
    canSteer: true, canSwitch: true, canRemove: true, canEditText: true, canRaise: true, attachments: [], author: null, position: id, ...change,
});

test('lists a message waiting for Yak above the composer, and nowhere else', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');

    await expect(page.getByTestId('thread-queued-messages')).toContainText('add docs afterwards');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('Next');
    await expect(page.getByTestId('queued-message-1')).toHaveCount(1);
    await expect(page.getByTestId('thread-conversation-scroller')).not.toContainText('add docs afterwards');
});

test('switches a message between waiting and steering, and offers steering only while Yak works', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages[0].mode = 'steer';
        props.queuedMessages.push(waiting(2, 'wait for the next turn', { canSteer: false, canSwitch: false }));
    });

    await page.getByTestId('queued-message-mode-1').click();
    expect((await yak.waitForSent('PATCH', '/threads/thread01/queued-messages/1')).body).toEqual({ mode: 'queue' });
    await expect(page.getByTestId('queued-message-mode-2')).toHaveAttribute('aria-disabled', 'true');
    await expect(page.getByTestId('queued-message-mode-2')).toHaveAttribute('data-mode', 'queue');
});

test('removes a waiting message with the X', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');
    yak.answer('DELETE', '/threads/thread01/queued-messages/1', () => {
        yak.props.queuedMessages = [];
        yak.props.queue = null;
    });

    await page.getByTestId('queued-message-remove-1').click();

    await yak.waitForSent('DELETE', '/threads/thread01/queued-messages/1');
    await expect(page.getByTestId('thread-queued-messages')).toHaveCount(0);
});

test('edits a waiting message in its row', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');
    yak.answer('PATCH', '/threads/thread01/queued-messages/1', (sent) => {
        yak.props.queuedMessages[0].text = sent.body.text;
    });

    await page.getByTestId('queued-message-edit-1').click();
    await expect(page.getByTestId('queued-message-input-1')).toHaveValue('add docs afterwards');
    await page.getByTestId('queued-message-input-1').fill('add docs and a changelog afterwards');
    await page.getByTestId('queued-message-save-1').click();

    expect((await yak.waitForSent('PATCH', '/threads/thread01/queued-messages/1')).body).toEqual({ text: 'add docs and a changelog afterwards' });
    await expect(page.getByTestId('queued-message-input-1')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-1')).toContainText('add docs and a changelog afterwards');
});

test('leaves the message as it was when an edit is cancelled', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');

    await page.getByTestId('queued-message-edit-1').click();
    await page.getByTestId('queued-message-input-1').fill('something else');
    await page.getByTestId('queued-message-cancel-1').click();

    await expect(page.getByTestId('queued-message-input-1')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-1')).toContainText('add docs afterwards');
    expect(yak.sentTo('PATCH', '/threads/thread01/queued-messages/1')).toEqual([]);
});

test('edits the latest waiting message when Up is pressed in an empty composer', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages.push(waiting(2, 'latest note'));
    });

    await page.getByTestId('thread-composer-input').press('ArrowUp');

    await expect(page.getByTestId('queued-message-input-2')).toHaveValue('latest note');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('add docs afterwards');
});

test('leaves the waiting message alone when Up is pressed in a composer with text', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('add docs afterwards');

    await page.getByTestId('thread-composer-input').fill('another thought');
    await page.getByTestId('thread-composer-input').press('ArrowUp');

    await expect(page.getByTestId('queued-message-input-1')).toHaveCount(0);
    await expect(page.getByTestId('thread-composer-input')).toHaveValue('another thought');
});

test('shows a person it was shared with the list, with Remove and the switch on any message and Edit on their own', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages[0] = { ...props.queuedMessages[0], canEditText: false };
        props.queuedMessages.push(waiting(2, 'my own note', { authorName: 'Priya Shah' }));
    });

    await expect(page.getByTestId('thread-queued-messages')).toContainText('add docs afterwards');
    await expect(page.getByTestId('queued-message-edit-1')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-edit-2')).toBeVisible();
    await expect(page.getByTestId('queued-message-remove-2')).toBeVisible();
    await expect(page.getByTestId('queued-message-mode-1')).toHaveAttribute('aria-disabled', 'false');
});

test('lists a message queued from Slack with its source, and lets the driver remove it without editing', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages.push(waiting(2, 'please also bump the changelog', { source: 'slack', sourceLabel: 'Slack', authorName: 'Sam', canEditText: false }));
    });

    await expect(page.getByTestId('queued-message-2')).toContainText('please also bump the changelog');
    await expect(page.getByTestId('queued-message-2')).toContainText('via Slack');
    await expect(page.getByTestId('queued-message-edit-2')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-remove-2')).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('keeps the composer on screen with a long list above it', async ({ yak, page }) => {
        await yak.open('thread/queue/waiting', (props) => {
            for (const id of [2, 3, 4, 5, 6, 7]) {
                props.queuedMessages.push(waiting(id, `note ${id}`));
            }
        });
        await expect(page.getByTestId('queued-message-7')).toBeAttached();

        await expect(page.getByTestId('thread-composer-input')).toBeInViewport();
        const height = await page.getByTestId('thread-queued-messages').evaluate((list) => list.getBoundingClientRect().height);
        expect(height).toBeLessThanOrEqual(168);
    });
});
