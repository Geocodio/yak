import type { Page } from 'playwright/test';
import type { LinearTicketsData } from '@/types/linear';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

const list = '/threads/new/linear-tickets';
const tab = (page: Page) => page.getByTestId('linear-drawer-tab');
const panel = (page: Page) => page.getByRole('complementary', { name: 'Your Linear tickets' });

/** A page without the tickets in it, for a person who has a list. */
async function open(yak: Yak, page: Page): Promise<LinearTicketsData> {
    const { props } = savedPage('new-thread/linear');
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.answer('GET', list, { json: props.linearTickets });
    await yak.open('shell/repositories', (repositories) => {
        const { repos, picker, defaultRepo, defaultVisibility } = props;
        repositories.nav = { ...repositories.nav, hasLinearTickets: true };
        repositories.newThread = { repos, picker, defaultRepo, defaultVisibility, lastPicks: null, hasLinear: true };
    });

    return props.linearTickets;
}

test('the tab pulls the tickets out over the page, in the color of the sidebar, and puts them away', async ({ yak, page }) => {
    await open(yak, page);
    expect(yak.sentTo('GET', list)).toHaveLength(0);

    await tab(page).click();
    await expect(page.getByTestId('linear-ticket-ENG-244')).toBeVisible();
    const colorOf = (testId: string) => page.getByTestId(testId).evaluate((element) => getComputedStyle(element).backgroundColor);
    expect(await colorOf('linear-tickets')).toBe(await colorOf('sidebar'));

    await panel(page).getByRole('button', { name: 'Close your Linear tickets' }).click();
    await expect(panel(page)).toHaveCount(0);
    await expect(tab(page)).toBeFocused();
});

test('Escape goes back from a ticket first, and then closes the tickets', async ({ yak, page }) => {
    await open(yak, page);
    await tab(page).click();
    await page.getByTestId('linear-ticket-ENG-244').getByRole('button', { name: /^Password reset/ }).click();
    await expect(page.getByTestId('linear-ticket-details')).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(page.getByTestId('linear-list')).toBeVisible();

    // A menu closes alone.
    await page.getByTestId('linear-view').click();
    await expect(page.getByTestId('linear-scope-cycle')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('linear-scope-cycle')).toHaveCount(0);
    await expect(panel(page)).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(panel(page)).toHaveCount(0);
});

test('a ticket starts a thread in the dialog over the page', async ({ yak, page }) => {
    await open(yak, page);
    yak.answer('GET', `${list}/ENG-244`, { json: { state: 'ready', data: { identifier: 'ENG-244', bodyHtml: '', assigneeName: null, parent: null, children: [], relations: [], takenBy: null, comments: [] }, updatedAt: null, error: null } });
    yak.answer('POST', '/threads', () => {});
    await tab(page).click();
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();

    const dialog = page.getByTestId('new-thread-dialog');
    await expect(panel(page)).toHaveCount(0);
    await expect(dialog.getByTestId('composer-ticket')).toContainText('ENG-244');
    await dialog.getByRole('button', { name: 'Remove ENG-244' }).click();
    await expect(dialog.getByTestId('composer-ticket')).toHaveCount(0);

    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await tab(page).click();
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();
    await dialog.getByTestId('start-thread-submit').click();
    expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ linear_issue: 'ENG-244', repo: 'acme/app' });
});

test('waits for the first list, and tries again when it does not come', async ({ yak, page }) => {
    const tickets = await open(yak, page);
    yak.answer('GET', list, { json: { ...tickets, fetched: { state: 'loading', data: null, updatedAt: null, error: null } } });
    await tab(page).click();
    await expect(page.getByTestId('linear-tickets-loading')).toBeVisible();

    await tab(page).click();
    yak.answer('GET', list, { status: 500 });
    await tab(page).click();
    await expect(page.getByTestId('linear-tickets-failed')).toBeVisible();

    yak.answer('GET', list, { json: tickets });
    await page.getByTestId('linear-tickets-failed').getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByTestId('linear-ticket-ENG-244')).toBeVisible();
});

test('a new list of Linear shows without a reload', async ({ yak, page, live }) => {
    const tickets = await open(yak, page);
    await tab(page).click();
    await expect(page.getByTestId('linear-ticket-ENG-244')).toBeVisible();

    yak.answer('GET', list, { json: { ...tickets, fetched: { ...tickets.fetched, data: { ...tickets.fetched.data, tickets: [] } } } });
    live.send('private-user.1', 'remote.changed', { props: ['linearTickets', 'issues'] });

    await expect(page.getByTestId('linear-none-mine')).toBeVisible();
});

test('there is no tab beside a list in the page, on a phone, or without Linear', async ({ yak, page }) => {
    await open(yak, page);
    await expect(tab(page)).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(tab(page)).toBeHidden();

    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open('new-thread/linear');
    await expect(panel(page)).toBeVisible();
    await expect(tab(page)).toHaveCount(0);
    await yak.open('shell/repositories', (props) => Reflect.deleteProperty(props.nav, 'hasLinearTickets'));
    await expect(tab(page)).toHaveCount(0);
});

test('the tickets slide away with their tab, and a click on the way brings them back', async ({ yak, page }) => {
    await open(yak, page);
    const drawer = page.getByTestId('linear-drawer');
    await tab(page).click();
    await expect(page.getByTestId('linear-ticket-ENG-244')).toBeVisible();
    await expect.poll(() => drawer.evaluate((element) => element.getAnimations().length)).toBe(0);

    await page.evaluate(() => {
        const button = document.querySelector<HTMLElement>('[data-testid="linear-drawer-tab"]')!;
        button.click();
        requestAnimationFrame(() => button.click());
    });
    await expect(drawer).toHaveAttribute('data-state', 'open');
    await expect.poll(() => drawer.evaluate((element) => element.getAnimations().length)).toBe(0);
    await expect(panel(page)).toBeInViewport({ ratio: 1 });

    await tab(page).click();
    await expect(drawer).toHaveAttribute('data-state', 'closed');
    const box = (await tab(page).boundingBox())!;
    expect(Math.abs(box.x + box.width - 1440)).toBeLessThanOrEqual(1);
});

test('with reduced motion the tickets open and close at once', async ({ yak, page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await open(yak, page);
    await tab(page).click();
    await expect(page.getByTestId('linear-ticket-ENG-244')).toBeVisible();
    expect(await page.getByTestId('linear-drawer').evaluate((element) => element.getAnimations().length)).toBe(0);

    await tab(page).click();
    await expect(panel(page)).toHaveCount(0);
});

test('Escape still works after a click on plain text in the tickets', async ({ yak, page }) => {
    await open(yak, page);
    await tab(page).click();
    await page.getByTestId('linear-ticket-ENG-244').getByRole('button', { name: /^Password reset/ }).click();
    await panel(page).getByRole('heading', { name: /^Password reset/ }).click();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('linear-list')).toBeVisible();

    await page.getByTestId('linear-cycle').getByText('Cycle 9', { exact: true }).click();
    await page.keyboard.press('Escape');
    await expect(panel(page)).toHaveCount(0);
});

test('"New thread" in the palette keeps the ticket of the dialog that is open', async ({ yak, page }) => {
    await open(yak, page);
    await tab(page).click();
    await page.getByRole('button', { name: 'Start a thread for ENG-244' }).click();
    const ticket = page.getByTestId('new-thread-dialog').getByTestId('composer-ticket');
    await expect(ticket).toContainText('ENG-244');

    await page.keyboard.press('ControlOrMeta+k');
    await page.getByTestId('app-palette').fill('new thread');
    await page.getByTestId('palette-action-new-thread').click();

    await expect(page.getByTestId('app-palette')).toHaveCount(0);
    await expect(ticket).toContainText('ENG-244');
});

test('the tickets stay away after a visit to the start screen, which has them in the page', async ({ yak, page }) => {
    // The rail loads the start screen ahead as soon as a page opens.
    yak.serve('home/start', (props) => {
        props.nav = { ...props.nav, hasLinearTickets: true };
        props.linearTickets = savedPage('new-thread/linear').props.linearTickets;
    });
    await open(yak, page);
    await tab(page).click();
    await expect(page.getByTestId('linear-ticket-ENG-244')).toBeVisible();

    await page.locator('a[href="/"]').first().click();
    await expect(page.getByTestId('start-screen')).toBeVisible();
    await expect(tab(page)).toHaveCount(0);
    await page.goBack();

    await expect(tab(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(page.getByTestId('linear-drawer')).toHaveAttribute('data-state', 'closed');
    await expect(panel(page)).toHaveCount(0);
});
