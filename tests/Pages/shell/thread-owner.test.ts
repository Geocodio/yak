import { expect, test } from '../support/yak.ts';
import { closeViewMenu } from './helpers.ts';

type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any

/** Moves two rows of the saved list into the group that the server sends for threads without an owner. */
function withoutOwner(props: { threadList: Json }): void {
    const list = props.threadList;
    const take = (id: string, stateLine: string): Json => {
        const row = [...list.needsYou, ...list.threads].find((candidate: Json) => candidate.id === id);
        list.needsYou = list.needsYou.filter((candidate: Json) => candidate !== row);
        list.threads = list.threads.filter((candidate: Json) => candidate !== row);

        return { ...row, viewerState: stateLine === 'Finished' ? 'your_turn' : 'needs_you', stateLine, starter: { key: 'yak', name: 'Yak', avatarUrl: null } };
    };
    list.needsOwner = [{ ...take('slack001', 'Asks a question'), needsYouDetail: 'Which page is slow?' }, take('linear01', 'Finished')];
    // The group starts folded; this person opened it.
    list.collapsedGroups = ['state:merged', 'open:no_owner'];
}

test('a thread without an owner is claimed from the sidebar, and the row says that it works', async ({ yak, page }) => {
    let answer = () => {};
    const isAnswered = new Promise<void>((resolve) => (answer = resolve));
    await yak.open('threads/new', withoutOwner);
    yak.answer('POST', '/threads/slack001/claim', async () => {
        await isAnswered;
        const list = yak.props.threadList;
        list.needsYou = [{ ...list.needsOwner[0], stateLine: 'Asked you a question' }, ...list.needsYou];
        list.needsOwner = list.needsOwner.slice(1);
    });
    const group = page.getByTestId('thread-group-no-owner');

    await expect(group.getByTestId('thread-group-count')).toHaveText('2');
    await expect(group.getByTestId('thread-state-line-slack001')).toHaveText('Which page is slow?');
    await expect(group.getByTestId('thread-state-line-linear01')).toHaveText(/^Finished \d+ hours ago$/);
    await expect(group.getByRole('img', { name: 'Without an owner' })).toHaveCount(2);
    await group.getByTestId('thread-title-slack001').hover();
    await expect(page.getByTestId('thread-tip-state')).toHaveText('Without an owner · Asks a question');
    await group.getByRole('button', { name: 'Claim Slack request' }).click();
    await expect(page.getByTestId('thread-claim-slack001')).toBeDisabled();
    answer();

    await expect(page.getByTestId('thread-group-needs-you').getByTestId('thread-state-line-slack001')).toHaveText('Which page is slow?');
    await expect(group.getByTestId('thread-group-count')).toHaveText('1');
    await expect(page.getByTestId('thread-claim-slack001')).toHaveCount(0);
});

for (const details of [['status', 'pull_request', 'starter'], []]) {
    test(`the row of a merged thread without an owner holds its Claim button, ${details.length > 0 ? 'and says that it is merged' : 'also when the person hides the status'}`, async ({ yak, page }) => {
        await yak.open('threads/new', (props: Json) => {
            withoutOwner(props);
            props.threadList.arrangement = { details };
            Object.assign(props.threadList.needsOwner[1], { viewerState: 'merged', stateLine: 'Merged' });
        });
        const row = page.getByTestId('thread-group-no-owner').locator('[data-thread-row="linear01"]');
        const claim = row.getByTestId('thread-claim-linear01');

        await expect(claim).toBeVisible();
        await expect(row.getByTestId('thread-state-line-linear01')).toHaveText(details.length > 0 ? ['Merged'] : []);
        const [outer, inner] = [(await row.boundingBox())!, (await claim.boundingBox())!];
        expect(inner.y + inner.height).toBeLessThanOrEqual(outer.y + outer.height);
    });
}

test('a claim that fails keeps the row and offers another try', async ({ yak, page }) => {
    let tries = 0;
    await yak.open('threads/new', withoutOwner);
    yak.answer('POST', '/threads/slack001/claim', () => {
        tries += 1;

        return tries === 1 ? { status: 500, body: 'Server error' } : undefined;
    });
    const row = page.getByTestId('thread-group-no-owner').locator('[data-thread-row="slack001"]');

    await page.getByTestId('thread-claim-slack001').click();
    await expect(row.getByRole('alert')).toHaveText('Could not claim');
    await row.getByRole('button', { name: 'Try again to claim Slack request' }).click();

    await expect(row.getByRole('alert')).toHaveCount(0);
    await expect.poll(() => tries).toBe(2);
});

test('the filter menu offers the threads without an owner as a filter of its own', async ({ yak, page }) => {
    await yak.open('threads/new', (props: Json) => {
        props.threadList.facets.starters.push({ key: 'no_owner', name: 'No owner', avatarUrl: null, count: 4 });
    });

    await page.getByTestId('thread-view-menu').click();
    await page.getByTestId('view-filter').click();
    await expect(page.getByTestId('thread-filter-owner-no_owner-count')).toHaveText('4');
    await page.getByTestId('thread-filter-owner-no_owner').click();
    await closeViewMenu(page);

    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('No owner');
});

test('the header of a thread without an owner offers to claim it, and then names the owner', async ({ yak, page }) => {
    // A narrow header leaves the badge out: the Claim button says enough.
    await page.setViewportSize({ width: 1720, height: 900 });
    await yak.open('thread/working', (props) => Object.assign(props.thread, { canClaim: true }));
    yak.answer('POST', `/threads/${yak.props.thread.id}/claim`, () => {
        Object.assign(yak.props.thread, { canClaim: undefined, ownerName: 'Jane Cooper' });
    });

    await expect(page.getByTestId('thread-no-owner')).toHaveText('No owner');
    await page.getByTestId('thread-claim').click();

    await expect(page.getByTestId('thread-owner')).toHaveText('Owned by Jane Cooper');
    await expect(page.getByTestId('thread-claim')).toHaveCount(0);
    await expect(page.getByTestId('thread-no-owner')).toHaveCount(0);
});

test('a thread that is open from the group stays on Mine, and any other thread without an owner opens Everyone', async ({ yak, page }) => {
    const open = (needsOwner: boolean) => yak.open('thread/working', (props: Json) => {
        const [row] = [...props.threadList.starred, ...props.threadList.needsYou, ...props.threadList.threads];
        props.listTab = 'everyone';
        props.threadList.needsOwner = needsOwner ? [{ ...row, id: props.thread.id }] : [];
    });

    await open(true);
    await expect(page.getByTestId('thread-view-menu')).toHaveText('Mine');

    await open(false);
    await expect(page.getByTestId('thread-view-menu')).toHaveText('Everyone');
});

test('on a phone the thread menu claims the thread, and offers another try when that fails', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await yak.open('thread/working', (props) => Object.assign(props.thread, { canClaim: true }));
    let tries = 0;
    yak.answer('POST', `/threads/${yak.props.thread.id}/claim`, () => {
        tries += 1;
        yak.props.thread.canClaim = tries === 1 ? true : undefined;

        return tries === 1 ? { status: 500, body: 'Server error' } : undefined;
    });
    const item = page.getByTestId('thread-menu-claim');

    await page.getByTestId('thread-menu').click();
    await expect(item).toHaveText('Claim thread');
    await item.click();
    await expect.poll(() => tries).toBe(1);
    await page.getByTestId('thread-menu').click();
    await expect(item).toHaveText('Could not claim. Try again');
    await item.click();
    await expect.poll(() => tries).toBe(2);
    await page.getByTestId('thread-menu').click();

    await expect(page.getByTestId('thread-menu-copy-link')).toBeVisible();
    await expect(item).toHaveCount(0);
});

test('the composer of a main thread says that the first message makes you the owner, until somebody owns it', async ({ yak, page }) => {
    const hint = page.getByTestId('thread-composer-hint');
    await yak.open('thread/conversation/alert-ci-failed');
    await expect(hint).toContainText('Your first message makes you the owner.');

    // Yak started this thread too, but a teammate claimed it.
    await yak.open('thread/conversation/alert-ci-failed', (props) => Object.assign(props.thread, { canClaim: undefined, ownerName: 'Priya Shah' }));
    await expect(page.getByTestId('thread-owner')).toHaveText('Owned by Priya Shah');
    await expect(hint).not.toContainText('makes you the owner');

    // A message in a sub-thread does not give its main thread an owner.
    await yak.open('thread/conversation/alert-ci-failed', (props) => Object.assign(props.thread, { parentThreadId: 'parent01' }));
    await expect(hint).toBeVisible();
    await expect(hint).not.toContainText('makes you the owner');
});

test('the owner hands the thread to a teammate from the menu, after a try that the server refuses', async ({ yak, page }) => {
    const saved = await yak.open('thread/cards/private-owner', (props) => Object.assign(props.thread, { canShare: true }));
    const id = yak.props.thread.id;
    const teammate = saved.answers![`/threads/${id}/share`].people.find((person: { role: string | null }) => person.role === null);
    let tries = 0;
    yak.answer('PUT', `/threads/${id}/owner`, () => {
        tries += 1;

        if (tries === 1) {
            return { status: 500, body: 'Server error' };
        }

        Object.assign(yak.props.thread, { canShare: false, ownerName: teammate.name });

        return undefined;
    });

    await page.getByTestId('thread-menu').click();
    await page.getByTestId('thread-menu-owner').click();
    await expect(page.getByTestId('change-owner-submit')).toBeDisabled();
    await page.getByTestId('change-owner-person').click();
    await page.getByRole('option', { name: teammate.name }).click();
    await page.getByTestId('change-owner-submit').click();
    await expect(page.getByTestId('change-owner-error')).toHaveText('Could not change the owner. Try again.');
    await page.getByTestId('change-owner-submit').click();

    await expect(page.getByTestId('change-owner-dialog')).toBeHidden();
    await expect(page.getByTestId('thread-owner')).toHaveText(`Owned by ${teammate.name}`);
    expect(yak.sentTo('PUT', `/threads/${id}/owner`).at(-1)?.body).toEqual({ user_id: teammate.id });
    await page.getByTestId('thread-menu').click();
    await expect(page.getByTestId('thread-menu-copy-link')).toBeVisible();
    await expect(page.getByTestId('thread-menu-owner')).toHaveCount(0);
});

test('a teammate who may share a thread but not give it away gets no Change owner', async ({ yak, page }) => {
    await yak.open('thread/cards/private-owner', (props) => Object.assign(props.thread, { canShare: true, canAssignOwner: false }));
    await page.getByTestId('thread-menu').click();

    await expect(page.getByTestId('thread-menu-copy-link')).toBeVisible();
    await expect(page.getByTestId('thread-menu-owner')).toHaveCount(0);
});
