import type { Page } from 'playwright/test';
import type { LinearTicketsData } from '@/types/linear';
import { boxOf } from '../phone/helpers.ts';
import { expect, test, type Yak } from '../support/yak.ts';

type Props = { linearTickets: LinearTicketsData; threadList: { projects: { openCount: number } } };

const wide = { width: 1440, height: 900 };
const panel = (page: Page) => page.getByRole('complementary', { name: 'Your Linear tickets' });
const ticket = (page: Page, identifier: string) => page.getByTestId(`linear-ticket-${identifier}`);
const text = { identifier: 'WEB-91', bodyHtml: '<p>The last column is gone.</p>', assigneeName: null as string | null, parent: null, children: [], relations: [], takenBy: null as string | null, comments: [] };
const group = (page: Page, key: string) => page.getByTestId(`linear-group-status:${key}`);
/** Opens the ticket and waits until the panel has its full width: the text wraps anew as it grows, so a button in it can move away from a click. */
const openTicket = async (page: Page) => {
    await ticket(page, 'ENG-244').getByRole('button', { name: /^Password reset/ }).click();
    await panel(page).evaluate((element) => Promise.all(element.getAnimations().map((animation) => animation.finished)));
};
const answered = (data: object | null, state = 'ready') => ({ json: { state, data, updatedAt: null, error: null } });

async function open(yak: Yak, page: Page, change?: (data: LinearTicketsData, props: Props) => void): Promise<void> {
    await page.setViewportSize(wide);
    await yak.open('new-thread/linear', (props: Props) => change?.(props.linearTickets, props));
    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered(text));
    yak.answer('GET', /\/images\//, { body: '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"/>', contentType: 'image/svg+xml' });
    yak.answer('PATCH', '/settings/linear-ticket-list', { status: 204 });
    yak.answer('POST', '/threads', () => {});
}

test('shows threads and tickets to start, and folds away what is under way or done', async ({ yak, page }) => {
    await open(yak, page);

    await expect(group(page, 'threads').getByRole('listitem')).toHaveCount(2);
    await expect(ticket(page, 'ENG-231').getByRole('link', { name: 'Open the thread of ENG-231' })).toHaveAttribute('href', '/threads/ticket01');
    await expect(group(page, 'Todo').getByRole('listitem').first()).toContainText('ENG-244');
    await expect(group(page, 'Todo').getByRole('listitem').nth(1)).toContainText('ENG-245');
    await expect(page.getByTestId('linear-cycle')).toContainText('Cycle 9ends Thursday2 of 10 done');

    const review = group(page, 'In Review');
    await expect(review.getByRole('listitem')).toHaveCount(0);
    await review.getByRole('button', { name: 'In Review' }).click();
    await expect(ticket(page, 'ENG-217')).toContainText('#415');
    await expect(ticket(page, 'ENG-217').getByRole('button', { name: /Start/ })).toHaveCount(0);
    expect((await yak.waitForSent('PATCH', '/settings/linear-ticket-list')).body).toEqual({ collapsed: ['status:In Review'] });

    await page.getByTestId('linear-tab-free').click();
    await expect(group(page, 'Todo').getByRole('listitem')).toHaveCount(2);
    await expect(group(page, 'threads')).toContainText('Priya Shah has a thread');

    await page.getByRole('button', { name: 'Linear team: all my teams' }).click();
    await page.getByRole('menuitem', { name: 'Website' }).or(page.getByRole('menuitemcheckbox', { name: 'Website' })).or(page.getByRole('menuitemradio', { name: 'Website' })).click();
    await expect(group(page, 'Todo').getByRole('listitem')).toHaveCount(1);
});

test('filters, groups and sorts the tickets, and keeps it on the account', async ({ yak, page }) => {
    await open(yak, page);
    await page.getByTestId('linear-view').click();
    await page.getByTestId('view-filter').click();
    await page.getByTestId('filter-labels').click();
    await expect(page.getByTestId('filter-labels-Bug-count')).toHaveText('2');
    await page.getByTestId('filter-labels-Customer').click();
    expect((await yak.waitForSent('PATCH', '/settings/linear-ticket-list')).body).toMatchObject({ filters: { labels: ['Customer'], hasThread: false } });
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('linear-list').getByRole('listitem')).toHaveCount(1);

    await page.getByTestId('linear-view-filters').click();
    await page.getByTestId('linear-view').click();
    await page.getByTestId('view-group').click();
    await page.getByTestId('view-group-project').click();
    await expect(page.getByTestId('linear-group-project:Account security').getByRole('listitem')).toHaveCount(1);
    expect((await yak.waitForSent('PATCH', '/settings/linear-ticket-list', 3)).body).toEqual({ group: 'project', subgroup: 'cycle' });
});

test('a filter on tickets without a label has a name the server can keep', async ({ yak, page }) => {
    await open(yak, page);
    await page.getByTestId('linear-view').click();
    await page.getByTestId('view-filter').click();
    await page.getByTestId('filter-labels').click();
    await page.getByRole('menuitemcheckbox', { name: /^No label/ }).or(page.getByRole('menuitem', { name: /^No label/ })).click();

    expect((await yak.waitForSent('PATCH', '/settings/linear-ticket-list')).body).toMatchObject({ filters: { labels: ['__none__'] } });
});

test('a saved filter on a team that left the list hides nothing', async ({ yak, page }) => {
    await open(yak, page, (data) => (data.arrangement = { filters: { teams: ['GONE'] } }));

    await expect(ticket(page, 'ENG-244')).toBeVisible();
    await expect(page.getByTestId('linear-view-filters')).toHaveCount(0);
});

test('the title menu picks the cycle, and a cut-off list says so only where tickets are missing', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => fetched.data !== null && (fetched.data.cutOff = ['rest']));
    await expect(ticket(page, 'ENG-244')).toBeVisible();
    await expect(page.getByTestId('linear-cut-off')).toHaveCount(0);

    await page.getByTestId('linear-view').click();
    await expect(page.getByTestId('linear-scope-cycle')).toHaveText('This cycleCycle 9');
    await expect(page.getByTestId('linear-scope-next')).toHaveText('Next cycleCycle 10');
    await page.getByTestId('linear-scope-open').click();
    await expect(page.getByTestId('linear-cycle')).toContainText('All open tickets');
    await expect(page.getByTestId('linear-cut-off')).toHaveCount(0);

    await page.getByTestId('linear-tab-free').click();
    await expect(page.getByTestId('linear-cut-off')).toContainText('could not load every ticket');
});

for (const { teams, notes } of [{ teams: [], notes: 1 }, { teams: ['ENG'], notes: 0 }, { teams: ['ENG', 'WEB'], notes: 0 }]) {
    test(`a cut-off backlog of a team without cycles counts only while that team is on screen: ${teams.join(' and ') || 'all teams'}`, async ({ yak, page }) => {
        await open(yak, page, (data) => {
            data.arrangement = { filters: { teams } };
            data.fetched.data?.cutOff.push('rest');
            data.fetched.data?.teams.push({ key: 'OPS', name: 'Operations', hasCycles: false, active: null, next: null });
        });
        await page.getByTestId('linear-tab-free').click();

        await expect(ticket(page, 'ENG-247')).toBeVisible();
        await expect(page.getByTestId('linear-cut-off')).toHaveCount(notes);
    });
}

test('leads to Linear from the top, and has a bottom line only when there is something to say', async ({ yak, page }) => {
    await open(yak, page);

    await expect(panel(page).getByRole('link', { name: 'Open Linear' })).toHaveAttribute('href', /^https:\/\/linear\.app\//);
    await expect(page.getByTestId('linear-bottom')).toHaveCount(0);

    await open(yak, page, (data) => (data.isPersonPicked = true));
    await expect(page.getByTestId('linear-bottom').getByRole('button', { name: /^Not / })).toBeVisible();
});

test('says that no ticket matches the filters', async ({ yak, page }) => {
    await open(yak, page, (data) => (data.arrangement = { filters: { labels: ['Gone'] } }));

    await expect(page.getByTestId('linear-none-match')).toBeVisible();
    await page.getByTestId('linear-none-match').getByRole('button', { name: 'Clear filters' }).click();
    await expect(ticket(page, 'ENG-244')).toBeVisible();
});

test('starts a thread for a ticket without a word, in the repository of the last one', async ({ yak, page }) => {
    await open(yak, page);
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();

    await expect(page.getByTestId('composer-ticket')).toContainText('ENG-244');
    await expect(page.getByTestId('composer-ticket-effect')).toHaveText('Repository from the last ENG ticket you started. Starting moves ENG-244 to in progress.');
    await expect(page.getByTestId('start-thread-description')).toBeFocused();
    await expect(page.getByRole('button', { name: 'ENG-244 is picked' })).toBeVisible();
    await page.getByTestId('start-thread-submit').click();

    const { body } = await yak.waitForSent('POST', '/threads');
    expect(body).toMatchObject({ linear_issue: 'ENG-244', repo: 'acme/app' });
});

test('a ticket of another repository drops the account picked by hand', async ({ yak, page }) => {
    await yak.open('new-thread/linear', (props) => {
        const [main] = props.picker.accounts;
        props.picker.accounts = [{ ...main, id: 1, name: 'Main' }, { ...main, id: 2, name: 'Spare' }];
        props.defaultRepo = 'acme/site';
    });
    await page.setViewportSize(wide);
    const account = page.getByRole('button', { name: 'Claude account' });
    await account.click();
    await page.getByRole('menuitemcheckbox', { name: 'Spare', exact: true }).click();
    await expect(account).toContainText('Spare');

    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();

    await expect(page.getByTestId('start-thread-repo')).toContainText('app');
    await expect(account).toContainText('Main');
});

test('asks for a repository when the team is new to the person, and gives the old one back', async ({ yak, page }) => {
    await open(yak, page);
    await page.getByTestId('linear-tab-free').click();
    await page.getByRole('button', { name: 'Start a thread for WEB-91' }).click();

    await expect(page.getByTestId('composer-ticket-effect')).toHaveText('Choose a repository for WEB-91. Starting assigns WEB-91 to you and moves it to in progress.');
    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();

    await page.getByRole('button', { name: 'Remove WEB-91' }).click();
    await expect(page.getByTestId('composer-ticket')).toHaveCount(0);
    await expect(page.getByTestId('start-thread-repo')).toContainText('app');
});

test('shows a ticket the way Linear does in a wider panel, and goes back to the list', async ({ yak, page }) => {
    await open(yak, page);
    const widthOf = async () => (await panel(page).boundingBox())?.width ?? 0;
    const listWidth = await widthOf();
    await openTicket(page);

    await expect.poll(widthOf).toBeGreaterThan(listWidth + 200);
    await expect(panel(page).getByRole('img', { name: 'The sign-in page' })).toHaveAttribute('src', /\/images\//);
    await expect(panel(page).locator('blockquote[data-callout="note"]')).toHaveText(/This only happens when/);
    await expect(page.getByTestId('linear-ticket-parent')).toContainText('ENG-190 Make two-factor work for every team');
    await expect(panel(page).getByRole('complementary', { name: 'Properties of the ticket' })).toContainText('BlockingENG-251');
    await expect(panel(page)).toContainText('Sam Reyes');
    await expect(page.getByTestId('linear-ticket-place')).toContainText('3 / 6');

    await panel(page).getByRole('button', { name: 'Next ticket' }).click();
    await expect(panel(page).getByRole('heading', { name: 'Say in the email what the link does' })).toBeVisible();
    await panel(page).getByRole('button', { name: 'Back to the list' }).click();
    await expect.poll(widthOf).toBe(listWidth);
    await expect(ticket(page, 'ENG-244').getByRole('button', { name: /^Password reset/ })).toBeFocused();

    await openTicket(page);
    await panel(page).getByRole('link', { name: /ENG-251/ }).first().click();
    await expect(panel(page).getByRole('heading', { name: 'Move the first customers to the new billing' })).toBeVisible();
    await panel(page).getByRole('button', { name: 'Start thread' }).click();
    await expect(page.getByTestId('composer-ticket')).toContainText('ENG-251');
});

test('waits for an image, and tries again when it did not load', async ({ yak, page }) => {
    await open(yak, page);
    let asked = 0;
    yak.answer('GET', /\/images\//, ({ query }) => (query.retry === '1' ? { body: '<svg xmlns="http://www.w3.org/2000/svg"/>', contentType: 'image/svg+xml' } : { status: ++asked === 1 ? 202 : 404 }));
    await openTicket(page);

    await expect(panel(page)).toContainText('This image did not load.');
    await panel(page).getByRole('button', { name: 'Try again' }).click();
    await expect(panel(page).locator('img[data-linear-image]')).toHaveAttribute('src', /\/images\//);
    await expect(panel(page).getByText('This image did not load.')).toHaveCount(0);
});

test('a ticket under way leads to its pull request, and a start is one step further', async ({ yak, page }) => {
    await open(yak, page, (data) => (data.arrangement = { collapsed: ['status:In Review'] }));
    yak.answer('GET', '/threads/new/linear-tickets/ENG-217', answered({ ...text, identifier: 'ENG-217' }));
    await ticket(page, 'ENG-217').getByRole('button').click();

    await expect(page.getByTestId('linear-ticket-note')).toHaveText('Linear has this ticket in “In Review”, with pull request #415.');
    await expect(panel(page).getByRole('link', { name: 'Open pull request' })).toHaveAttribute('href', 'https://github.com/acme/app/pull/415');
    await expect(panel(page).getByRole('button', { name: 'Start thread' })).toHaveCount(0);
    await panel(page).getByRole('button', { name: 'More actions' }).click();
    await page.getByRole('menuitem', { name: 'Start a thread anyway' }).click();
    await expect(page.getByTestId('composer-ticket')).toContainText('ENG-217');
});

test('says that a ticket is gone, or that Linear did not answer', async ({ yak, page }) => {
    await open(yak, page);
    yak.answer('GET', '/threads/new/linear-tickets/ENG-244', answered(null, 'unreachable'));
    await openTicket(page);
    await expect(page.getByTestId('linear-ticket-failed')).toBeVisible();

    yak.answer('GET', '/threads/new/linear-tickets/ENG-244', answered(null));
    await page.getByTestId('linear-ticket-failed').getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByTestId('linear-ticket-gone')).toBeVisible();
    await expect(panel(page).getByRole('button', { name: 'Start thread' })).toHaveCount(0);
});

test('an open ticket covers the composer where there is no room for both', async ({ yak, page }) => {
    await open(yak, page);
    await page.setViewportSize({ width: 1330, height: 800 });
    await openTicket(page);
    const covers = async () => (await panel(page).boundingBox())?.width === (await panel(page).locator('..').boundingBox())?.width;
    const screenWidth = (await panel(page).locator('..').boundingBox())?.width ?? 0;

    expect(screenWidth).toBeLessThan(980);
    await expect.poll(covers).toBe(true);
});

test('says that somebody else took the ticket, and that Linear sent no text', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => fetched.data !== null && (fetched.data.repositoryByTeam.WEB = 'acme/site'));
    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered(null, 'unreachable'));
    await page.getByTestId('linear-tab-free').click();
    await page.getByRole('button', { name: 'Start a thread for WEB-91' }).click();

    await expect(page.getByTestId('composer-ticket-failed')).toContainText('Linear did not send the text of WEB-91.');
    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();

    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered({ ...text, takenBy: 'Priya Shah' }));
    await page.getByTestId('composer-ticket-failed').getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByTestId('composer-ticket-taken')).toContainText('Priya Shah has WEB-91 now.');
    await page.getByRole('button', { name: 'Start anyway' }).click();
    expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ linear_issue: 'WEB-91', repo: 'acme/site' });
});

test('waits for the newest text of the ticket before the start', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => fetched.data !== null && (fetched.data.repositoryByTeam.WEB = 'acme/site'));
    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered(text, 'refreshing'));
    await page.getByTestId('linear-tab-free').click();
    await page.getByRole('button', { name: 'Start a thread for WEB-91' }).click();

    await expect(page.getByTestId('composer-ticket')).toContainText('Reading');
    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();

    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered(text, 'unreachable'));
    await expect(page.getByTestId('composer-ticket-old')).toContainText('Could not reach Linear.');
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
});

test('stops waiting for a newer text that never comes, and starts with the one it has', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => fetched.data !== null && (fetched.data.repositoryByTeam.WEB = 'acme/site'));
    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered(text, 'refreshing'));
    await page.getByTestId('linear-tab-free').click();
    await page.getByRole('button', { name: 'Start a thread for WEB-91' }).click();
    await expect(page.getByTestId('composer-ticket')).toContainText('Reading');

    await expect(async () => {
        await page.clock.runFor(1500);
        await expect(page.getByTestId('composer-ticket-old')).toContainText('Could not reach Linear.', { timeout: 50 });
    }).toPass({ intervals: [10], timeout: 10_000 });
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
});

test('a taken ticket still needs a repository', async ({ yak, page }) => {
    await open(yak, page);
    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered({ ...text, takenBy: 'Priya Shah' }));
    await page.getByTestId('linear-tab-free').click();
    await page.getByRole('button', { name: 'Start a thread for WEB-91' }).click();

    await expect(page.getByTestId('composer-ticket-taken').getByRole('button', { name: 'Start anyway' })).toBeDisabled();
});

test('a ticket of a private Linear team starts a thread for the person alone, until they pick Team', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => {
        for (const entry of fetched.data?.tickets ?? []) {
            entry.isTeamPrivate = entry.identifier === 'ENG-244';
        }
    });
    await page.getByTestId('start-visibility-team').click();
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();

    await expect(page.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('start-private-note')).toContainText('ENG-244 is from a private Linear team');

    await page.getByRole('button', { name: 'Remove ENG-244' }).click();
    await expect(page.getByTestId('start-visibility-team')).toHaveAttribute('aria-pressed', 'true');

    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();
    await page.getByTestId('start-visibility-team').click();
    await page.getByTestId('start-thread-submit').click();
    expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ linear_issue: 'ENG-244', visibility: 'team' });
});

test('a ticket of a private Linear team takes the thread out of the project that was picked before', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }, { threadList }) => {
        threadList.projects.openCount = 1;
        fetched.data?.tickets.forEach((entry) => (entry.isTeamPrivate = true));
    });
    yak.answer('GET', '/projects/list', { json: { projects: [{ id: 'prjct009', name: 'Search', tone: 1, isClosed: false, isPinned: false, linearNumber: null, linearName: null, openThreadCount: 1, issueKeys: [] }], linear: { state: 'fresh', data: [], updatedAt: null, error: null } } });
    await page.getByTestId('start-project-pick').click();
    await page.getByRole('option', { name: /^Search/ }).click();
    await expect(page.getByTestId('start-visibility-team')).toHaveAttribute('aria-pressed', 'true');

    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();

    await expect(page.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
    await page.getByTestId('start-thread-submit').click();
    const sent = (await yak.waitForSent('POST', '/threads')).body;
    expect(sent).toMatchObject({ linear_issue: 'ENG-244', visibility: 'private' });
    expect(sent).not.toHaveProperty('project');
});

test('a ticket from a list that does not say whether its team is private counts as private', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => fetched.data?.tickets.forEach((entry) => Reflect.deleteProperty(entry, 'isTeamPrivate')));
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();

    await expect(page.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');
});

test('an idea leaves the ticket out', async ({ yak, page }) => {
    await open(yak, page);
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();
    await page.getByTestId('start-mode-idea').click();

    await expect(page.getByTestId('composer-ticket')).toHaveCount(0);
    await page.getByTestId('start-thread-description').fill('What if tickets wrote themselves');
    await page.getByTestId('start-thread-submit').click();
    expect((await yak.waitForSent('POST', '/threads')).body).not.toHaveProperty('linear_issue');
});

test.describe('without a list', () => {
    const states: { name: string; shows: string; change: (data: LinearTicketsData) => void }[] = [
        { name: 'the first read', shows: 'linear-tickets-loading', change: (data) => (data.fetched = { state: 'loading', data: null, updatedAt: null, error: null }) },
        { name: 'Linear is down', shows: 'linear-tickets-failed', change: (data) => (data.fetched = { state: 'unreachable', data: null, updatedAt: null, error: 'x' }) },
        { name: 'Linear is down with an old list', shows: 'linear-tickets-stale', change: (data) => (data.fetched.state = 'unreachable') },
        { name: 'the list is read again', shows: 'linear-tickets-refreshing', change: (data) => (data.fetched.state = 'refreshing') },
        { name: 'the sign-in expired', shows: 'linear-expired', change: (data) => Object.assign(data, { connection: 'expired', canConnect: true, fetched: { ...data.fetched, data: null } }) },
        { name: 'Linear was never connected', shows: 'linear-none', change: (data) => Object.assign(data, { connection: 'none', canConnect: true, fetched: { ...data.fetched, data: null } }) },
        { name: 'the cycle is finished', shows: 'linear-cycle-done', change: ({ fetched }) => fetched.data !== null && (fetched.data.tickets = fetched.data.tickets.filter(({ stateType, isMine }) => stateType === 'completed' || !isMine)) },
        { name: 'nothing is left to start', shows: 'linear-none-ready', change: ({ fetched }) => fetched.data !== null && (fetched.data.tickets = fetched.data.tickets.filter(({ stateType, isMine }) => stateType === 'started' || !isMine)) },
        { name: 'nothing is assigned', shows: 'linear-none-mine', change: ({ fetched }) => fetched.data !== null && (fetched.data.tickets = []) },
    ];

    for (const { name, shows, change } of states) {
        test(name, async ({ yak, page }) => {
            await open(yak, page, change);
            await expect(page.getByTestId(shows)).toBeVisible();
        });
    }

    test('a retry asks again', async ({ yak, page }) => {
        await open(yak, page, (data) => (data.fetched = { state: 'unreachable', data: null, updatedAt: null, error: 'x' }));
        yak.answer('GET', '/threads/new/linear-tickets', { json: {} });
        await page.getByRole('button', { name: 'Try again' }).click();
        expect((await yak.waitForSent('GET', '/threads/new/linear-tickets')).query).toEqual({ retry: '1' });
    });

    test('a person that Linear does not know picks themselves', async ({ yak, page }) => {
        await open(yak, page, ({ fetched }) => fetched.data !== null && Object.assign(fetched.data, { person: null, teams: [], tickets: [] }));
        yak.answer('GET', '/threads/new/linear-people', answered([{ name: 'Jane Cooper', email: 'jane@old.example' }, { name: 'Sam Reyes', email: 'sam@example.com' }] as object));
        yak.answer('PUT', '/threads/new/linear-people', () => {});

        await expect(page.getByTestId('linear-unknown-person')).toContainText('Nobody in Linear uses jane@example.com.');
        await page.getByRole('button', { name: 'Pick yourself' }).click();
        await page.getByRole('searchbox', { name: 'Search people in Linear' }).fill('jane');
        await expect(page.getByTestId('linear-person')).toHaveCount(1);
        await page.getByTestId('linear-person').click();
        expect((await yak.waitForSent('PUT', '/threads/new/linear-people')).body).toEqual({ email: 'jane@old.example' });
        await expect(page.getByTestId('linear-person-picker')).toHaveCount(0);
    });
});

test('on a phone the tickets are under the composer, and a ticket opens in a sheet', async ({ yak, page }) => {
    await open(yak, page);
    await page.setViewportSize({ width: 390, height: 844 });

    await expect(page.getByTestId('start-screen').getByTestId('linear-tickets')).toBeVisible();
    await ticket(page, 'ENG-244').getByRole('button', { name: /^Password reset/ }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Start thread' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByTestId('composer-ticket')).toBeInViewport();
});

test('the new-thread sheet of a phone leads to the tickets', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const { props } = await yak.open('new-thread/linear');
    await yak.open('home/start', (home) => {
        const { repos, picker, defaultRepo, defaultVisibility } = props;
        home.newThread = { repos, picker, defaultRepo, defaultVisibility, lastPicks: null, hasLinear: true };
    });
    await page.getByRole('button', { name: 'New thread' }).first().click();
    yak.serve('new-thread/linear');
    await page.getByTestId('new-thread-linear').click();

    // The tickets stand below the composer, so the button lands on them, and no keyboard covers them.
    await expect(ticket(page, 'ENG-244')).toBeInViewport();
    await expect(page.getByTestId('new-thread-dialog')).toHaveCount(0);
    await expect(page.getByTestId('start-thread-description')).not.toBeFocused();
});

for (const [where, viewport] of [['on a phone', { width: 382, height: 678 }], ['beside the composer', wide]] as const) {
    test(`the cycle line ${where} shows a short name whole, and a long one leaves room for the team filter`, async ({ yak, page }) => {
        const name = (label: string) => page.getByTestId('linear-cycle').getByText(label, { exact: true });
        const isCut = (label: string) => name(label).evaluate((element) => element.scrollWidth > element.clientWidth);
        await page.setViewportSize(viewport);
        await yak.open('new-thread/linear');
        await expect(name('Cycle 9')).toBeVisible();
        expect(await isCut('Cycle 9')).toBe(false);

        const long = 'Billing migration and invoice cleanup sprint';
        await yak.open('new-thread/linear', (props: Props) => {
            for (const team of props.linearTickets.fetched.data?.teams ?? []) {
                if (team.active !== null) {
                    team.active.label = long;
                }
            }
        });
        await expect(name(long)).toBeVisible();
        expect(await isCut(long)).toBe(true);
        const [line, filter] = [await boxOf(page.getByTestId('linear-cycle')), await boxOf(page.getByRole('button', { name: 'Linear team: all my teams' }))];
        expect(filter.x + filter.width).toBeLessThanOrEqual(line.x + line.width);
    });
}
