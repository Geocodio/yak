import type { Page } from 'playwright/test';
import type { LinearTicketsData } from '@/types/linear';
import { expect, test, type Yak } from '../support/yak.ts';

type Props = { linearTickets: LinearTicketsData };

const wide = { width: 1440, height: 900 };
const panel = (page: Page) => page.getByRole('complementary', { name: 'Your Linear tickets' });
const ticket = (page: Page, identifier: string) => page.getByTestId(`linear-ticket-${identifier}`);
const text = { identifier: 'WEB-91', bodyHtml: '<p>The last column is gone.</p>', labels: [], takenBy: null as string | null, comments: [] };
const answered = (data: object | null, state = 'ready') => ({ json: { state, data, updatedAt: null, error: null } });

async function open(yak: Yak, page: Page, change?: (data: LinearTicketsData) => void): Promise<void> {
    await page.setViewportSize(wide);
    await yak.open('new-thread/linear', (props: Props) => change?.(props.linearTickets));
    yak.answer('GET', '/threads/new/linear-tickets/WEB-91', answered(text));
    yak.answer('POST', '/threads', () => {});
}

test('lists what is left in the cycle and what nobody has', async ({ yak, page }) => {
    await open(yak, page, ({ fetched }) => {
        const [first, second] = fetched.data?.tickets ?? [];
        Object.assign(first.thread ?? {}, { state: 'review_for_you' });
        Object.assign(second.thread ?? {}, { state: 'working' });
    });

    await expect(page.getByTestId('linear-group-waiting').getByRole('listitem')).toHaveCount(1);
    await expect(page.getByTestId('linear-group-going').getByRole('listitem')).toHaveCount(2);
    await expect(page.getByTestId('linear-group-todo').getByRole('listitem').first()).toContainText('ENG-244');
    await expect(page.getByTestId('linear-cycle')).toContainText('Cycle 9ends Thursday2 of 8 done');
    await expect(ticket(page, 'ENG-231').getByRole('link', { name: 'Open the thread of ENG-231' })).toHaveAttribute('href', '/threads/ticket01');

    await page.getByRole('button', { name: 'Show 2 done' }).click();
    await expect(ticket(page, 'ENG-198')).toBeVisible();

    await page.getByTestId('linear-tab-free').click();
    await expect(page.getByTestId('linear-group-loose').getByRole('listitem')).toHaveCount(2);
    await expect(page.getByTestId('linear-group-held')).toContainText('Priya Shah has a thread');

    await page.getByRole('button', { name: 'Linear team: all my teams' }).click();
    await page.getByRole('menuitem', { name: 'Website' }).or(page.getByRole('menuitemcheckbox', { name: 'Website' })).or(page.getByRole('menuitemradio', { name: 'Website' })).click();
    await expect(page.getByTestId('linear-group-loose').getByRole('listitem')).toHaveCount(1);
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

test('shows the text of a ticket before the start', async ({ yak, page }) => {
    await open(yak, page);
    await ticket(page, 'ENG-244').getByRole('button', { name: /^Password reset/ }).click();

    await expect(panel(page)).toContainText('Expected: the link opens the form for a new password.');
    await expect(panel(page)).toContainText('Sam Reyes');
    await panel(page).getByRole('button', { name: 'Start thread' }).click();
    await expect(page.getByTestId('composer-ticket')).toContainText('ENG-244');
    await expect(page.getByTestId('linear-tickets')).toBeVisible();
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
    await page.getByTestId('new-thread-linear').click();

    await expect(page.getByTestId('linear-tickets')).toBeVisible();
    await expect(page.getByTestId('new-thread-dialog')).toHaveCount(0);
});
