import { expect, savedPage, test } from '../support/yak.ts';

test('the header lists every pull request of the family in merge order', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests');

    await expect(page.getByTestId('thread-header-pull-requests')).toContainText('2 pull requests');
    await page.getByTestId('thread-header-pull-requests').click();
    await expect(page.getByTestId('thread-header-pull-requests-popup')).toBeVisible();
    await expect(page.getByTestId('pull-requests-heading')).toContainText('2 of 2 pull requests open');
    await expect(page.getByTestId('pull-request-line-7')).toContainText('merge this one first');
    await expect(page.getByTestId('open-all-pull-requests')).toContainText('Open all 2 in GitHub');
});

for (const [name, viewport, button] of [['the header', { width: 1280, height: 800 }, 'thread-header-pull-requests'], ['a phone', { width: 390, height: 844 }, 'phone-pull-request']] as const) {
    test(`${name} lists a pull request that merges in its own sub-thread below the ones it can merge, with the way there`, async ({ yak, page }) => {
        await page.setViewportSize(viewport);
        await yak.open('thread/families/pull-requests');
        const menu = savedPage('thread/pull-request-menu/one-clean').answers!['/threads/thread01/pull-requests'];
        yak.answer('GET', '/threads/thread01/pull-requests', { json: { ...menu, afterMerge: { remainingWork: null, staysOpenBecause: 'A pull request is still open.', otherOpenPullRequests: 1 }, pullRequests: [{ ...menu.pullRequests[0], number: 7, url: yak.props.familyPullRequests[0].url }] } });
        await page.getByTestId(button).click();

        await expect(page.getByTestId('pull-requests-heading')).toHaveText('2 pull requests');
        await expect(page.getByTestId('merge-button')).toBeVisible();
        await expect(page.getByTestId('merge-button-other')).toHaveCount(0);
        await expect(page.getByTestId('after-merge')).toHaveText('The thread stays open: a pull request is still open.');
        await expect(page.getByTestId('pull-requests-apart').getByTestId('pull-request-line-12')).toHaveAttribute('href', '/threads/cd000002');
    });

    test(`${name} leads to each sub-thread when all of them merge on their own`, async ({ yak, page }) => {
        await page.setViewportSize(viewport);
        await yak.open('thread/families/pull-requests');
        yak.answer('GET', '/threads/thread01/pull-requests', { json: { ...savedPage('thread/pull-request-menu/one-clean').answers!['/threads/thread01/pull-requests'], pullRequests: [] } });
        await page.getByTestId(button).click();

        const apart = page.getByTestId('pull-requests-apart');
        await expect(apart.getByTestId('pull-request-line-7')).toHaveAttribute('href', '/threads/cd000001');
        await expect(apart.getByTestId('pull-request-line-12')).toHaveAttribute('href', '/threads/cd000002');
        await expect(page.getByText('In merge order', { exact: true })).toHaveCount(0);
    });
}

test('the header names each sub-thread without its own pull request with its state, and counts only real pull requests', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests', (props) => {
        const [first, second] = props.board!.rows;
        props.board!.rows = [
            first,
            { ...second, pullRequest: null },
            { ...second, key: 'update-the-app', threadId: 'cd000003', name: 'update-the-app', state: 'failed', stateText: 'Failed', pullRequest: null },
            { ...second, key: 'planned', threadId: null, name: 'Later part', state: 'planned', stateText: 'Planned', pullRequest: null },
            { ...second, key: 'over', threadId: 'cd000004', name: 'Finished part', state: 'done', stateText: 'Done', pullRequest: null },
        ];
    });

    await expect(page.getByTestId('thread-header-pull-requests')).toContainText('2 pull requests');
    await page.getByTestId('thread-header-pull-requests').click();
    const list = page.getByTestId('without-pull-request');

    await expect(list.getByRole('listitem')).toHaveText(['Widget pageAsks you', 'Update the appFailed', 'Later partPlanned']);
    await expect(list.getByRole('link')).toHaveCount(2);
    await expect(list.getByRole('link', { name: 'Update the app' })).toHaveAttribute('href', '/threads/cd000003');
});

test('the sidebar shows pull request numbers on the main row and on each sub-thread row, and the open row is the current page', async ({ yak, page }) => {
    await yak.open('thread/families/sub-thread');

    await expect(page.getByTestId('thread-pull-requests-thread01')).toContainText('#7');
    await expect(page.getByTestId('thread-pull-requests-cd000001')).toContainText('#7');
    await expect(page.getByTestId('thread-row-cd000001').getByRole('link')).toHaveAttribute('aria-current', 'page');
});

test('a sub-thread row is one line with the name of its part and says when it asks you', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests', (props) => {
        props.thread.title = 'Launch the widget';
    });

    await expect(page.getByTestId('thread-title-cd000001')).toContainText('Widget API');
    await expect(page.getByTestId('thread-title-cd000002')).toContainText('Widget page');
    await expect(page.getByTestId('thread-title-cd000002')).toContainText('asks you');
    await expect.poll(() => page.getByTestId('thread-row-cd000002').evaluate((element) => (element as HTMLElement).offsetHeight)).toBeLessThan(34);
});

test('a closed thread opens the Closed tab and Back to Mine returns', async ({ yak, page }) => {
    await yak.open('thread/working', (props) => {
        props.listTab = 'closed';
    });

    await expect(page.getByTestId('thread-view-menu')).toHaveText('Closed');
    await expect(page.getByTestId('thread-list-back')).toBeVisible();
    await page.getByTestId('thread-list-back-button').click();
    await expect(page.getByTestId('thread-view-menu')).toHaveText('Mine');
    await expect(page.getByTestId('thread-list-back')).toHaveCount(0);
});

test('Back returns to the saved view that a closed thread took the list away from', async ({ yak, page }) => {
    const view = { id: 7, name: 'Failing', filter: 'mine' as const, sources: [], starters: [], repos: [], grouping: 'state' as const, options: { pullRequests: ['failing'] }, isShared: false, isMine: true, ownerName: 'Jane Doe', isHidden: false };
    const stored = { pullRequests: ['failing'], viewId: 7 };
    await page.addInitScript((value) => window.localStorage.setItem('yak.threadList.filters', value), JSON.stringify(stored));
    await yak.open('thread/working', (props) => {
        props.listTab = 'closed';
        props.threadList!.views = [view];
    });

    await expect(page.getByTestId('thread-view-menu')).toHaveText('Closed');
    await page.getByTestId('thread-list-back-button').click();

    await expect(page.getByTestId('thread-view-menu')).toHaveText('Failing');
    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Checks failing');
});

test('the shortcuts dialog lists the keys for pull requests, questions and the board', async ({ yak, page }) => {
    await yak.open('thread/working');
    await page.getByTestId('app-shell').press('?');

    for (const shortcut of ['openAllPullRequests', 'nextQuestion', 'startPlan', 'openBoardRow']) {
        await expect(page.getByTestId(`shortcut-${shortcut}`)).toBeVisible();
    }
});

test('failures with the same title are one row with a count and say Failed in words', async ({ yak, page }) => {
    const fail = (list: { needsYou: object[] }) => Object.assign(list.needsYou[0], { isFailed: true, failureCount: 3, needsYouReason: null, needsYouLabel: null, viewerState: 'needs_you', stateLine: 'Failed', status: 'failed', title: 'Fix the flaky test', children: [] });
    const list = savedPage('thread/families/pull-requests').answers!['/threads/list'];
    fail(list);
    yak.answer('GET', '/threads/list', { json: list });
    await yak.open('thread/families/pull-requests', (props) => fail(props.threadList!));

    await expect(page.getByTestId('thread-failure-count-thread01')).toContainText('×3');
    await expect(page.getByTestId('thread-row-thread01')).toContainText('Failed');
});
