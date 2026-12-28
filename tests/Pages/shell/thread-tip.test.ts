import { expect, test } from '../support/yak.ts';

type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any

const LONG_TITLE = 'Move every checkout service to the new address format and keep the old one readable for a release';
const pullRequest = (number: number, extra: Json = {}): Json => ({ number, url: `https://github.com/acme/app/pull/${number}`, state: 'open', ciStatus: 'passing', repo: 'acme/app', additions: 1, deletions: 1, changedFiles: 1, review: null, ...extra });
const rowOf = (props: Json, id: string): Json => [...props.threadList.needsYou, ...props.threadList.threads].find((row: Json) => row.id === id);

test('hovering a thread shows what its row cuts off or hides, beside the list', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        Object.assign(rowOf(props, 'parent01'), {
            title: LONG_TITLE,
            viewerState: 'review_for_you',
            stateLine: 'Checks passed · your review',
            isPrivate: true,
            isPublic: true,
            workType: 'research',
            source: { key: 'linear', label: 'Linear', reference: 'ACME-142', url: null },
            starter: { key: 'user:2', name: 'Priya Shah', avatarUrl: null },
            pullRequests: [pullRequest(88, { review: { tone: 'fail', mustFix: 2, activity: null } }), pullRequest(231, { state: 'merged', repo: 'acme/web', review: { tone: null, mustFix: 0, activity: 'limit' } })],
        });
    });
    const row = page.getByTestId('thread-row-parent01').getByRole('link').first();
    await expect(row).not.toContainText('acme/app');

    // Over the picture of who started it, which used to have a tooltip of its own.
    await page.getByTestId('thread-starter-parent01').hover();

    const tip = page.getByRole('tooltip');
    await expect(tip).toHaveCount(1);
    await expect(tip).toContainText(LONG_TITLE);
    await expect(tip.getByTestId('thread-tip-state')).toHaveText('Review for you · Checks passed · your review');
    await expect(tip.getByRole('definition')).toHaveText([
        'Research',
        'Linear ACME-142, by Priya Shah',
        'acme/appPublic, anyone can read it',
        '#88Open, checks passed2Yak review: 2 to fix#231Mergedacme/webthe review stopped on the usage limit',
        '1 starting',
        'Private',
        /^(Today|Yesterday|\w+, \w+ \d+), 5:30\sAM$/,
    ]);
    // The line about the review reads as a sentence of its own, also when no verdict comes before it.
    await expect(tip.getByText('the review stopped on the usage limit')).toHaveJSProperty('innerText', 'The review stopped on the usage limit');
    const list = (await page.getByTestId('thread-list-panel').boundingBox())!;
    await expect.poll(async () => (await tip.boundingBox())!.x).toBeGreaterThanOrEqual(list.x + list.width - 8);
});

test('the tooltip leaves out what a thread does not have and says why it failed', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        Object.assign(rowOf(props, 'blocked1'), { isFailed: true, stateLine: 'Failed', needsYouLabel: 'Failed', needsYouDetail: 'The package registry did not answer.' });
    });

    await page.getByTestId('thread-title-blocked1').hover();

    const tip = page.getByRole('tooltip');
    await expect(tip.getByTestId('thread-tip-state')).toHaveText('Needs you · Failed');
    await expect(tip).toContainText('The package registry did not answer.');
    await expect(tip.getByRole('term')).toHaveText(['Type', 'Started from', 'Repository', 'Visibility', 'Last activity']);
});

test('keyboard focus opens the tooltip of a sub-thread with its state on the board', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        Object.assign(rowOf(props, 'parent01').children[0], { name: 'Address API', title: LONG_TITLE, state: 'waiting', stateText: 'Asks Priya' });
    });

    // The part waits for somebody else, so its family starts folded.
    await page.getByTestId('thread-toggle-parent01').click();
    await page.keyboard.press('Tab');

    await expect(page.getByTestId('thread-row-child001').getByRole('link')).toBeFocused();
    await expect(page.getByRole('tooltip')).toContainText(LONG_TITLE);
    await expect(page.getByRole('tooltip').getByTestId('thread-tip-state')).toHaveText('Asks Priya');
});
