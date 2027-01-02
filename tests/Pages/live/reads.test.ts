import { expect, savedPage, test } from '../support/yak.ts';

/* A thread page reads its data again when an event says that it changed, and not on a timer. */

const thread = '/threads/thread01';
const stack = `${thread}/stack`;

test('a page where nothing changes reads nothing again, also while sub-threads work', async ({ yak, page }) => {
    await yak.open('thread/families/stack');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await page.clock.runFor(2_000);
    await yak.waitForSent('GET', thread, 2);
    const reads = () => [yak.sentTo('GET', thread).length, yak.sentTo('GET', stack).length];
    const before = reads();

    await page.clock.runFor(45_000);

    expect(reads()).toEqual(before);
});

test('a published change reads the page and the stack again', async ({ yak, page }) => {
    await yak.open('thread/families/stack');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await page.clock.runFor(2_000);
    await yak.waitForSent('GET', thread, 2);
    const before = [yak.sentTo('GET', thread).length, yak.sentTo('GET', stack).length];

    await yak.announceChange();

    await yak.waitForSent('GET', thread, before[0] + 1);
    await yak.waitForSent('GET', stack, before[1] + 1);
});

test('the board shows the new steps of a sub-thread that goes on working', async ({ yak, page }) => {
    const row = page.getByTestId('board-row-sct00001');
    const child = (step: string, stepsKey: string) => yak.append('child', { childThreadId: 'sct00001', kind: 'implement', state: 'working', step, stepsKey });
    const plan = (state: string) => {
        yak.props.board.rows.find(({ threadId }: { threadId: string }) => threadId === 'sct00001').steps = [{ title: 'Read the code', state }, { title: 'Write the test', state: 'pending' }];
    };
    await yak.open('thread/families/stack');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await page.clock.runFor(2_000);
    await yak.waitForSent('GET', thread, 2);
    plan('active');
    child('Read', 'one');
    await expect(row.getByTestId('board-row-steps')).toHaveText('Plan · 0 of 2 done');
    const reads = yak.sentTo('GET', thread).length;

    child('Bash', 'one');
    await expect(row).toContainText('Bash');
    expect(yak.sentTo('GET', thread)).toHaveLength(reads);

    plan('done');
    child('Bash', 'two');
    await expect(row.getByTestId('board-row-steps')).toHaveText('Plan · 1 of 2 done');
});

test('the page of a sub-thread reads the stack again for a change of its main thread, and on a timer only while the socket is down', async ({ yak, page }) => {
    const own = '/threads/cd000001/stack';
    const parent = 'private-thread.thread01';
    await yak.open('thread/families/sub-thread');
    await expect.poll(() => yak.live.hasSubscriber(parent)).toBe(true);
    await page.clock.runFor(2_000);
    const reads = () => yak.sentTo('GET', own).length;
    const quiet = reads();
    await page.clock.runFor(30_000);
    expect(reads()).toBe(quiet);

    const child = (state: string, step: string) => yak.live.send(parent, 'thread.event', { sequence: 900, type: 'child', data: { childThreadId: 'cd000002', state, step }, createdAt: '2026-03-02T09:31:00+00:00' });
    child('working', 'Bash');
    await yak.waitForSent('GET', own, quiet + 1);
    // Another step of the same state changes no tab; the next state does, so its read is the only one that comes.
    child('working', 'Read');
    child('done', 'Read');
    await yak.waitForSent('GET', own, quiet + 2);
    await page.clock.runFor(1_000);
    expect(reads()).toBe(quiet + 2);

    await yak.live.goDown();
    await expect.poll(() => yak.live.hasSubscriber(parent)).toBe(false);
    await page.clock.runFor(10_000);
    await yak.waitForSent('GET', own, quiet + 3);
});

test('the page of a sub-thread reads the stack again when its main thread changes, and when the socket is back', async ({ yak, page }) => {
    const own = '/threads/cd000001/stack';
    const parent = 'private-thread.thread01';
    await yak.open('thread/families/sub-thread');
    await expect.poll(() => yak.live.hasSubscriber(parent)).toBe(true);
    await page.clock.runFor(2_000);
    const reads = () => yak.sentTo('GET', own).length;
    const quiet = reads();

    yak.live.send(parent, 'thread.event', { sequence: 900, type: 'thread', data: { showKey: 'other' }, createdAt: '2026-03-02T09:31:00+00:00' });
    await yak.waitForSent('GET', own, quiet + 1);

    await yak.live.goDown();
    await expect.poll(() => yak.live.hasSubscriber(parent)).toBe(false);
    yak.live.comeBack();
    await expect.poll(() => yak.live.hasSubscriber(parent)).toBe(true);
    await yak.waitForSent('GET', own, quiet + 2);
});

test('the list of pull requests reads again for a change, and once a minute for a change on GitHub', async ({ yak, page }) => {
    const list = `${thread}/pull-requests`;
    await yak.open('thread/pull-request-menu/several', undefined, `${thread}?panel=pull-requests`);
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await yak.waitForSent('GET', list, 1);
    await page.clock.runFor(2_000);
    const reads = () => yak.sentTo('GET', list).length;
    const quiet = reads();

    await yak.announceChange();
    await yak.waitForSent('GET', list, quiet + 1);
    await page.clock.runFor(50_000);
    expect(reads()).toBe(quiet + 1);

    await page.clock.runFor(10_000);
    await yak.waitForSent('GET', list, quiet + 2);
});

test('the board reads again once a minute while a pull request is open', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await page.clock.runFor(2_000);
    await yak.waitForSent('GET', thread, 2);
    const before = yak.sentTo('GET', thread).length;
    await page.clock.runFor(50_000);
    expect(yak.sentTo('GET', thread)).toHaveLength(before);

    await page.clock.runFor(10_000);
    await yak.waitForSent('GET', thread, before + 1);
});

test('a person who loses access gets the page that says so, in place of the thread', async ({ yak, page }) => {
    await yak.open('thread/families/stack');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await expect(page.getByTestId('thread-board')).toBeVisible();
    yak.answer('GET', thread, { status: 403, headers: { 'X-Inertia': 'true' }, json: { ...savedPage('thread/cards/unavailable-private'), url: thread } });

    await yak.announceChange();

    await expect(page.getByText('This thread is private')).toBeVisible();
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(false);
});
