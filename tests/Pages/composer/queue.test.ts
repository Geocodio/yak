import { expect, test, type Yak } from '../support/yak.ts';

type Props = Yak['props'];
type Row = Props['queuedMessages'][number];

/** Another message waiting for the next turn, as the server describes one. */
const waiting = (id: number, text: string, change: Partial<Row> = {}): Row => ({
    id, text, mode: 'queue', source: 'thread', sourceLabel: null, authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00',
    canSteer: true, canSwitch: true, canRemove: true, canEditText: true, canRaise: true, attachments: [], author: null, position: id, ...change,
});

test('shows a waiting message once, in the thread, and counts it in the composer', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');

    const list = page.getByTestId('thread-conversation-scroller').getByTestId('thread-queued-messages');
    await expect(list).toContainText('add docs afterwards');
    await expect(list).toContainText('Queued · click to send now');
    await expect(page.getByTestId('queued-message-1')).toHaveCount(1);
    await expect(page.getByTestId('thread-composer')).not.toContainText('add docs afterwards');
    await expect(page.getByTestId('thread-working-bar')).toContainText('1 queued');
});

test('fades every waiting message in step, and keeps still for a person who wants less motion', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages.push(waiting(2, 'second'), waiting(3, 'third'));
    });
    await expect(page.getByTestId('queued-messages-label')).toHaveText('3 queued · click to send now');

    const fades = () => page.evaluate(() => document.getAnimations().filter((animation) => (animation as CSSAnimation).animationName === 'queued-fade').length);
    expect(await fades()).toBe(1);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    expect(await fades()).toBe(0);
});

test('sends a waiting message into the running turn with a click on its text', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages.push(waiting(2, 'then the changelog'));
    });
    let answer = (): void => {};
    const answered = new Promise<void>((resolve) => { answer = resolve; });
    yak.answer('PATCH', '/threads/thread01/queued-messages/2', async () => {
        await answered;
        yak.props.queuedMessages.pop();
    });

    await page.getByTestId('queued-message-2').getByText('then the changelog').click();

    await expect(page.getByTestId('queued-message-2')).toContainText('Sending now');
    await expect(page.getByTestId('queued-message-2')).toHaveAttribute('data-state', 'sending');
    await expect(page.getByTestId('queued-message-1')).toHaveAttribute('data-state', 'queued');
    expect((await yak.waitForSent('PATCH', '/threads/thread01/queued-messages/2')).body).toEqual({ mode: 'steer' });
    answer();
    await expect(page.getByTestId('queued-message-2')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-1')).toBeVisible();
});

test('sends two waiting messages clicked right after each other', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages.push(waiting(2, 'then the changelog'));
    });
    yak.answer('PATCH', '/threads/thread01/queued-messages/*', () => new Promise<void>(() => {}));

    await page.getByTestId('queued-message-send-1').click();
    await yak.waitForSent('PATCH', '/threads/thread01/queued-messages/1');
    await page.getByTestId('queued-message-send-2').click();
    await yak.waitForSent('PATCH', '/threads/thread01/queued-messages/2');

    await expect(page.getByTestId('queued-message-2')).toHaveAttribute('data-state', 'sending');
    await expect(page.getByTestId('queued-message-1')).toHaveAttribute('data-state', 'sending');
});

for (const [why, reply] of [['the turn could not take it', undefined], ['the server fails', { status: 500, json: {} }]] as const) {
    test(`keeps a message queued and says so when ${why}`, async ({ yak, page }) => {
        await yak.open('thread/queue/waiting');
        yak.expectedErrors = /500/;
        yak.answer('PATCH', '/threads/thread01/queued-messages/1', () => reply);

        await page.getByTestId('queued-message-send-1').click();

        await expect(page.getByTestId('queued-message-error-1')).toHaveText('Could not send it now. It is still queued.');
        await expect(page.getByTestId('queued-message-send-1')).toBeVisible();
    });
}

test('drops the failed send once a stop leaves no turn to send into, also for the next turn', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting');
    await page.getByTestId('queued-message-send-1').click();
    await expect(page.getByTestId('queued-message-error-1')).toBeVisible();
    yak.answer('POST', '/threads/thread01/stop', () => {
        yak.props.composer.state = 'idle';
    });

    await page.getByTestId('thread-stop').click();

    await expect(page.getByTestId('queued-message-error-1')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-1')).toBeVisible();

    yak.answer('POST', '/threads/thread01/messages', () => {
        yak.props.composer.state = 'working';
    });
    await page.getByTestId('thread-composer-input').fill('carry on');
    await page.getByTestId('thread-composer-input').press('Enter');

    await expect(page.getByTestId('queued-message-send-1')).toBeVisible();
    await expect(page.getByTestId('queued-message-error-1')).toHaveCount(0);
});

test('offers to send now only what a running turn can take', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages[0] = waiting(1, 'please rename this', { source: 'github_review', sourceLabel: 'GitHub', canSteer: false, canSwitch: false });
        props.queuedMessages.push(waiting(2, 'on its way', { mode: 'steer', position: null }));
    });

    await expect(page.getByTestId('thread-queued-messages')).toContainText('Queued via GitHub · gets its own turn');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('Yak reads it at its next step');
    await expect(page.locator('[data-testid^="queued-message-send-"]')).toHaveCount(0);
});

test('shows a report from sub-threads as text of Yak, not of the person it runs for', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages = [waiting(1, 'Results from sub-threads', { source: 'stack', canSteer: false, canSwitch: false, canRemove: false, canEditText: false })];
    });

    await expect(page.getByTestId('thread-queued-messages')).toContainText('Queued · starts after the current work');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('Yak');
    await expect(page.getByTestId('thread-queued-messages')).not.toContainText('Jane Cooper');
});

/** Seven waiting messages: the first five and the newest show, and the sixth folds. */
const sevenWaiting = (props: Props): void => {
    for (const id of [2, 3, 4, 5, 6, 7]) {
        props.queuedMessages.push(waiting(id, `note ${id}`));
    }
};

test('folds what comes between the first five and the newest', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', sevenWaiting);

    await expect(page.getByTestId('queued-message-5')).toBeVisible();
    await expect(page.getByTestId('queued-message-6')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-7')).toBeVisible();
    await page.getByTestId('queued-messages-more').click();
    await expect(page.getByTestId('queued-message-6')).toBeVisible();
});

test('keeps a message in view that is sent while many wait', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', sevenWaiting);
    let answer = (): void => {};
    const answered = new Promise<void>((resolve) => { answer = resolve; });
    yak.answer('POST', '/threads/thread01/messages', async () => {
        await answered;
        yak.props.queuedMessages.push(waiting(8, 'one more thing'));
    });

    await page.getByTestId('thread-composer-input').fill('one more thing');
    await page.getByTestId('thread-composer-input').press('Enter');

    await expect(page.getByTestId('queued-message-arriving')).toContainText('one more thing');
    answer();
    await expect(page.getByTestId('queued-message-8')).toContainText('one more thing');
    await expect(page.getByTestId('queued-messages-more')).toHaveText('Show 2 more');
});

test('keeps an open edit and the focus when a newer message regroups the list', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', sevenWaiting);
    yak.answer('POST', '/threads/thread01/messages', () => {
        yak.props.queuedMessages.push(waiting(8, 'one more thing'));
    });
    await page.getByTestId('queued-message-edit-7').click();
    await page.getByTestId('queued-message-input-7').fill('half a thought');

    await page.getByTestId('thread-composer-input').fill('one more thing');
    await page.getByTestId('thread-composer-input').press('Enter');

    await expect(page.getByTestId('queued-message-8')).toBeVisible();
    await expect(page.getByTestId('queued-message-input-7')).toHaveValue('half a thought');
    await expect(page.getByTestId('thread-composer-input')).toBeFocused();
});

test('keeps an open decision form and a failed send in view when a newer message arrives', async ({ yak, page }) => {
    await yak.open('thread/families/queue-working', (props) => {
        const [row] = props.queuedMessages;
        props.queuedMessages = [1, 2, 3, 4, 5, 6, 7].map((id) => ({ ...row, id, text: `note ${id}`, position: id, canSteer: true, canSwitch: true, canRaise: true }));
    });
    const arrive = async (id: number): Promise<void> => {
        yak.answer('POST', '/threads/thread01/messages', () => {
            yak.props.queuedMessages.push({ ...yak.props.queuedMessages[0], id, text: `note ${id}`, position: id });
        });
        await page.getByTestId('thread-composer-input').fill(`note ${id}`);
        await page.getByTestId('thread-composer-input').press('Enter');
        await expect(page.getByTestId(`queued-message-${id}`)).toBeVisible();
    };
    await page.getByTestId('queued-message-7').hover();
    await page.getByTestId('queued-message-raise-7').click();
    await page.getByTestId('raise-decision-reason').fill('These two cannot both be done.');
    await arrive(8);
    await expect(page.getByTestId('raise-decision-reason')).toHaveValue('These two cannot both be done.');

    await page.getByTestId('raise-decision-cancel').click();
    await expect(page.getByTestId('queued-message-7')).toHaveCount(0);
    await page.getByTestId('queued-message-send-8').click();
    await expect(page.getByTestId('queued-message-error-8')).toBeVisible();
    await arrive(9);
    await expect(page.getByTestId('queued-message-error-8')).toBeVisible();
});

test('opens the fold when Up edits a message behind it', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        sevenWaiting(props);
        props.queuedMessages[6].canEditText = false;
    });
    await expect(page.getByTestId('queued-message-6')).toHaveCount(0);

    await page.getByTestId('thread-composer-input').press('ArrowUp');

    await expect(page.getByTestId('queued-message-input-6')).toHaveValue('note 6');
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
    await expect(page.getByTestId('queued-message-send-1')).toBeVisible();
});

test('lists a message queued from Slack with its source, and lets the driver remove it without editing', async ({ yak, page }) => {
    await yak.open('thread/queue/waiting', (props) => {
        props.queuedMessages.push(waiting(2, 'please also bump the changelog', { source: 'slack', sourceLabel: 'Slack', authorName: 'Sam', canEditText: false }));
    });

    await expect(page.getByTestId('queued-message-2')).toContainText('please also bump the changelog');
    await expect(page.getByTestId('thread-queued-messages')).toContainText('Queued via Slack');
    await expect(page.getByTestId('queued-message-edit-2')).toHaveCount(0);
    await expect(page.getByTestId('queued-message-remove-2')).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('sends with a tap on the text, and keeps the other actions in a menu', async ({ yak, page }) => {
        await yak.open('thread/queue/waiting');
        await expect(page.getByTestId('queued-messages-label')).toHaveText('Queued · tap to send now');
        await expect(page.getByTestId('thread-composer-input')).toHaveAttribute('placeholder', 'Add a message');

        await page.getByTestId('queued-message-menu-1').tap();
        await page.getByTestId('queued-message-edit-1').tap();
        await expect(page.getByTestId('queued-message-input-1')).toHaveValue('add docs afterwards');
        await page.getByTestId('queued-message-cancel-1').tap();
        expect(yak.sentTo('PATCH', '/threads/thread01/queued-messages/1')).toEqual([]);

        await page.getByTestId('queued-message-send-1').tap();
        expect((await yak.waitForSent('PATCH', '/threads/thread01/queued-messages/1')).body).toEqual({ mode: 'steer' });
    });
});
