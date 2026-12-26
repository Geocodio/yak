import { expect, jane, priya, test } from '../support/yak.ts';
import { openTeam, twoPeople } from './helpers.ts';

const faces = '[data-testid="thread-presence"] [data-person-id]';
const typing = (page: import('playwright/test').Page) => page.getByTestId('thread-typing');

test('shows who else has the thread open', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);

    await expect(page.locator(faces)).toHaveCount(2);
    await expect(page.locator(faces).first()).toHaveAttribute('data-person-id', String(jane.id));
    await expect(other.page.locator(faces)).toHaveCount(2);
    await expect(other.page.locator(faces).first()).toHaveAttribute('data-person-id', String(priya.id));
    await expect(page.getByTestId('thread-row-presence-thread01')).toBeVisible();
    await expect(page.getByTestId('thread-starter-thread01')).toHaveCount(0);
});

test('removes a person who closes the thread', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    // The row names who started the thread only to somebody else, so the one who stays is not the starter.
    await expect(page.getByTestId('thread-presence')).toBeVisible();

    await other.page.goto('about:blank');

    await expect(page.getByTestId('thread-presence')).toHaveCount(0);
    await expect(page.getByTestId('thread-row-presence-thread01')).toHaveCount(0);
});

test('forgets who is here while the socket is down and shows them again after a reconnect', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await expect(page.getByTestId('thread-row-presence-thread01')).toBeVisible();

    await yak.live.goDown();
    // The connection counts as lost after ten seconds of failing to come back.
    await page.clock.runFor(11_000);

    await expect(page.getByTestId('thread-presence')).toHaveCount(0);
    await expect(page.getByTestId('thread-row-presence-thread01')).toHaveCount(0);

    yak.live.comeBack();
    await page.clock.runFor(30_000);
    await other.page.clock.runFor(30_000);

    await expect(page.locator(faces)).toHaveCount(2);
});

test('shows nothing to one person in two tabs', async ({ yak, join, page }) => {
    const second = await join();
    await openTeam(yak);
    await openTeam(second);
    await expect.poll(() => yak.live.hasSubscriber('presence-thread-presence.thread01')).toBe(true);
    await expect(page.getByTestId('thread-header')).toBeVisible();
    await page.clock.fastForward(1000);

    for (const tab of [page, second.page]) {
        await expect(tab.getByTestId('thread-presence')).toHaveCount(0);
        await expect(tab.getByTestId('thread-row-presence-thread01')).toHaveCount(0);
    }
});

test('shows nothing new to a person alone', async ({ yak, page }) => {
    await openTeam(yak);
    await expect.poll(() => yak.live.hasSubscriber('presence-thread-presence.thread01')).toBe(true);

    await page.getByTestId('thread-composer-input').pressSequentially('draft');

    await expect(page.getByTestId('thread-composer-input')).toHaveValue('draft');
    await page.clock.fastForward(1000);
    await expect(page.getByTestId('thread-presence')).toHaveCount(0);
    await expect(typing(page)).toHaveCount(0);
    expect(yak.live.whispers).toEqual([]);
});

test('shows four faces and a count for five people', async ({ yak, join, page }) => {
    const people = [priya, ...['Sam Lee', 'Elena Costa', 'Robin Park'].map((name, index) => ({ id: 3 + index, name, initials: name.split(' ').map((part) => part[0]).join('') }))];
    const browsers = await Promise.all(people.map(() => join()));
    await page.setViewportSize({ width: 1440, height: 800 });
    // A long title is what the faces could squeeze.
    await openTeam(yak, undefined, (props: { thread: { title: string } }) => {
        props.thread.title = 'Plan the quarterly import review with the whole team and the vendor';
    });
    await Promise.all(people.map((person, index) => openTeam(browsers[index], person)));

    await expect(page.locator(faces)).toHaveCount(4);
    await expect(page.getByTestId('thread-presence').getByTestId('thread-presence-more')).toHaveText('+1');
    // The faces never run over the title, which keeps room to read: they are beside it, or on the row below with the buttons.
    const title = (await page.getByTestId('thread-title').boundingBox())!;
    const presence = (await page.getByTestId('thread-presence').boundingBox())!;
    expect(title.x + title.width <= presence.x + 1 || title.y + title.height <= presence.y + 1).toBe(true);
    expect(title.width).toBeGreaterThanOrEqual(100);
});

test('shows no presence while the live connection is down from the start', async ({ yak, page }) => {
    await yak.live.goDown();

    await openTeam(yak);

    await expect(page.getByTestId('thread-header')).toBeVisible();
    await expect(page.getByTestId('thread-presence')).toHaveCount(0);
});

test('keeps presence out of the phone web view', async ({ yak, page }) => {
    await yak.open('thread/live/team', (props) => {
        props.embed = { bridge: 1 };
    });

    await expect(page.getByTestId('thread-conversation')).toBeVisible();
    await expect(page.getByTestId('thread-presence')).toHaveCount(0);
    await page.clock.fastForward(1000);
    expect(yak.live.hasSubscriber('presence-thread-presence.thread01')).toBe(false);
});

test('shows that a teammate is writing, without the text', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);

    await other.page.getByTestId('thread-composer-input').pressSequentially('secret draft');

    await expect(typing(page)).toContainText('Priya is writing to Yak');
    await expect(page.getByText('secret draft')).toHaveCount(0);

    await page.clock.fastForward(8000);

    await expect(typing(page)).toHaveCount(0);
});

test('clears the typing line when the teammate sends', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await other.page.getByTestId('thread-composer-input').pressSequentially('a question');
    await expect(typing(page)).toBeVisible();

    await other.page.getByTestId('thread-composer-input').press('Enter');

    await expect(other.page.getByTestId('thread-composer-input')).toHaveValue('');
    await expect(typing(page)).toHaveCount(0);
});

test('clears the typing line when the teammate leaves', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await other.page.getByTestId('thread-composer-input').pressSequentially('half a thought');
    await expect(typing(page)).toBeVisible();

    await other.page.goto('about:blank');

    await expect(typing(page)).toHaveCount(0);
});

test('a page hidden for a minute leaves the viewing channel but stays on the presence channel', async ({ yak, page }) => {
    const presence = 'presence-thread-presence.thread01';
    const viewing = 'presence-thread-viewing.thread01';
    const setVisibility = (state: 'hidden' | 'visible') =>
        page.evaluate((value) => {
            Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => value });
            document.dispatchEvent(new Event('visibilitychange'));
        }, state);
    await openTeam(yak);
    await expect.poll(() => yak.live.hasSubscriber(presence)).toBe(true);
    await expect.poll(() => yak.live.hasSubscriber(viewing)).toBe(true);

    await setVisibility('hidden');
    await page.clock.runFor(59_000);
    expect(yak.live.hasSubscriber(viewing)).toBe(true);

    await page.clock.runFor(1_000);
    await expect.poll(() => yak.live.hasSubscriber(viewing)).toBe(false);
    expect(yak.live.hasSubscriber(presence)).toBe(true);

    await setVisibility('visible');
    await expect.poll(() => yak.live.hasSubscriber(viewing)).toBe(true);
    expect(yak.live.hasSubscriber(presence)).toBe(true);
});
