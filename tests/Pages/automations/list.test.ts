import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

type Row = { id: string; name: string };
const idOf = (yak: { props: { automations: Row[]; builtInRows?: Row[] } }, name: string): string => ([...yak.props.automations, ...(yak.props.builtInRows ?? [])].find((row) => row.name === name) as Row).id;

/** The server holds the request until the test lets it go, so the page can be seen while it waits. */
function gate(): { wait: Promise<void>; release: () => void } {
    let release = (): void => undefined;
    const wait = new Promise<void>((resolve) => {
        release = resolve;
    });

    return { wait, release };
}

async function isInsideTheScreen(page: Page): Promise<boolean> {
    return page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);
}

test.describe('a team that has made no automation', () => {
    test('asks what to keep an eye on, offers five templates, and lists what Yak already does', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await expect(page.getByTestId('automations-empty')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'What do you want to keep an eye on?' })).toBeVisible();
        await expect(page.getByTestId('automation-template')).toHaveText(['CI run-time', 'Flaky tests', 'Security advisories', 'Weekly digest', 'Thread retro']);
        await expect(page.getByRole('heading', { name: 'Yak already does these' })).toBeVisible();
        await expect(page.getByTestId('automation-row').first()).toContainText('Built in');
        await expect(page.getByTestId('automation-set-up')).toBeDisabled();
    });

    test('a template writes its sentence into the box and sends nothing', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await page.getByRole('button', { name: 'Flaky tests' }).click();

        await expect(page.getByTestId('automation-text')).toHaveValue(/^Some of our tests fail and then pass on a re-run/);
        await expect(page.getByTestId('automation-text')).toBeFocused();
        await expect(page.getByTestId('automation-set-up')).toBeEnabled();
        expect(yak.sentTo('POST', '/automations/setup')).toHaveLength(0);
    });

    test('opens the library of ideas, finds one by a word and a group, and writes its sentence into the box', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await page.getByTestId('automation-library-toggle').click();
        await expect(page.getByTestId('automation-library')).toBeVisible();
        await expect(page.getByTestId('automation-idea')).toHaveCount(33);

        await page.getByRole('button', { name: /^Act like a user/ }).click();
        await expect(page.getByTestId('automation-idea')).toHaveCount(6);

        await page.getByTestId('automation-library-search').fill('readme');
        await expect(page.getByTestId('automation-idea')).toHaveText([/README setup/]);
        await page.getByTestId('automation-idea').click();

        await expect(page.getByTestId('automation-text')).toHaveValue(/^Once a month, set the project up from scratch using only the README/);
        expect(yak.sentTo('POST', '/automations/setup')).toHaveLength(0);

        await page.getByTestId('automation-library-search').fill('nothing like this');
        await expect(page.getByTestId('automation-library-empty')).toBeVisible();
    });

    test('draws the board while the request waits, and sends the sentence with the time zone', async ({ yak, page }) => {
        await yak.open('automations/empty');
        const server = gate();
        yak.answer('POST', '/automations/setup', async () => {
            await server.wait;
        });

        await page.getByTestId('automation-text').fill('Our CI keeps getting slower');
        await page.getByTestId('automation-set-up').click();

        await expect(page.getByTestId('automation-drawing')).toBeVisible();
        await expect(page.getByTestId('automation-set-up')).toContainText('Drawing it');
        await expect(page.getByTestId('automation-text')).toHaveAttribute('readonly', '');
        server.release();
        await expect(page.getByTestId('automation-drawing')).toHaveCount(0);
        expect((await yak.waitForSent('POST', '/automations/setup')).body).toEqual({ text: 'Our CI keeps getting slower', timezone: 'UTC' });
    });

    test('keeps the sentence and says what went wrong', async ({ yak, page }) => {
        await yak.open('automations/empty');
        yak.answer('POST', '/automations/setup', () => {
            yak.props.errors = { text: 'Yak could not start a setup run. Try again in a minute.' };
        });

        await page.getByTestId('automation-text').fill('Our CI keeps getting slower');
        await page.getByTestId('automation-set-up').click();

        await expect(page.getByTestId('automation-describe-error')).toContainText('Yak could not start a setup run. Try again in a minute.');
        await expect(page.getByTestId('automation-text')).toHaveValue('Our CI keeps getting slower');
        await expect(page.getByTestId('automation-set-up')).toBeEnabled();
    });

    test('sends with the keyboard', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await page.getByTestId('automation-text').fill('Tell me when a release goes out');
        await page.getByTestId('automation-text').press('Control+Enter');

        expect((await yak.waitForSent('POST', '/automations/setup')).body).toMatchObject({ text: 'Tell me when a release goes out' });
    });

    test('says that it needs a repository first, and sends nothing', async ({ yak, page }) => {
        await yak.open('automations/empty', (props) => {
            props.hasRepositories = false;
        });

        await page.getByTestId('automation-text').fill('Our CI keeps getting slower');

        await expect(page.getByTestId('automation-no-repositories')).toContainText('Yak needs a repository to look at first');
        await expect(page.getByTestId('automation-set-up')).toBeDisabled();
    });
});

test.describe('a team with automations', () => {
    test('puts what needs the person first, with the way to it', async ({ yak, page }) => {
        await yak.open('automations/list');
        const needs = page.getByTestId('needs-you-item');

        await expect(page.getByTestId('automations-needs-you')).toBeVisible();
        await expect(needs).toHaveCount(4);
        await expect(needs.nth(0)).toContainText('Dependency upgrades asks: Laravel 14 is out');
        await expect(needs.nth(0).getByTestId('needs-you-action')).toHaveText('Answer');
        await expect(needs.nth(0).getByTestId('needs-you-action')).toHaveAttribute('href', /^\/threads\/[a-z0-9]+$/);
        await expect(needs.nth(1)).toContainText('Stale flags drafted 2 threads for you to start');
        await expect(needs.nth(1).getByTestId('needs-you-action')).toHaveAttribute('href', `/automations/${idOf(yak, 'Stale flags')}`);
        await expect(needs.nth(2)).toContainText('Trim CI run-time suggests a change');
        await expect(needs.nth(2).getByTestId('needs-you-action')).toHaveText('See the change');
        await expect(needs.nth(3).getByTestId('needs-you-action')).toHaveText('Turn on again');
        await expect(needs.nth(3)).toContainText('Pest migration is paused. Nobody looked at its work for 14 days.');
        // The needs-you group is above the describe box and the list.
        const order = await page.evaluate(() => ['automations-needs-you', 'automation-describe', 'automation-list'].map((id) => document.querySelector(`[data-testid="${id}"]`)?.getBoundingClientRect().top ?? -1));
        expect([...order].sort((a, b) => a - b)).toEqual(order);
    });

    test('lists custom and built-in automations together, each row one link to its page', async ({ yak, page }) => {
        await yak.open('automations/list');
        const rows = page.getByTestId('automation-row');

        await expect(page.getByRole('heading', { name: 'Automations', exact: true })).toBeVisible();
        const link = rows.filter({ hasText: 'Trim CI run-time' }).getByTestId('automation-link');
        await expect(link).toHaveAttribute('href', `/automations/${idOf(yak, 'Trim CI run-time')}`);
        await expect(link).toContainText('Every weekday at 6:00 AM in app');
        await expect(link).toContainText('Found something');
        await expect(link.getByTestId('automation-status')).toHaveText('On');
        await expect(rows.filter({ hasText: 'Fix flaky tests' })).toContainText('Built in');
        await expect(rows.filter({ hasText: 'Fix flaky tests' }).getByTestId('automation-link')).toHaveAttribute('href', `/automations/${idOf(yak, 'Fix flaky tests')}`);
        await expect(rows.filter({ hasText: 'Fix CI failures' })).toContainText('Built in');
        await expect(rows.filter({ hasText: 'Fix CI failures' }).getByTestId('automation-link')).toHaveCount(0);
    });

    test('says every state in words, and shows what starts an automation that has no time', async ({ yak, page }) => {
        await yak.open('automations/list');
        const status = (name: string) => page.getByTestId('automation-row').filter({ hasText: name }).getByTestId('automation-status');

        await expect(status('Security advisories')).toHaveText('Last run failed');
        await expect(status('Pest migration')).toHaveText('Paused');
        await expect(status('Repair broken previews')).toHaveText('Off');
        await expect(page.getByTestId('automation-row').filter({ hasText: 'Learn from closed pull requests' })).toContainText('When a pull request was merged, once a day');
        await expect(page.getByTestId('automation-row').filter({ hasText: 'Release checklist' })).toContainText('When called');
        await expect(page.getByTestId('automation-row').filter({ hasText: 'Stale flags' })).toContainText('in app and api');
    });

    test('draws no run outlines for a row without runs, and tells a stopped run from an empty slot', async ({ yak, page }) => {
        await yak.open('automations/list', (props) => {
            props.automations.find((row: Row) => row.name === 'Trim CI run-time').runs = [];
        });
        const strip = (name: string) => page.getByTestId('automation-row').filter({ hasText: name }).getByTestId('automation-run-strip');

        await expect(strip('Trim CI run-time')).toHaveAttribute('aria-label', 'No runs yet');
        await expect(strip('Trim CI run-time').locator('i')).toHaveCount(1);
        await expect(strip('Security advisories').locator('i')).toHaveCount(24);
        await expect(page.getByTestId('automation-legend')).toContainText('Stopped by the check');
    });

    test('does not overwrite typed text when an idea is picked, unless it is asked for', async ({ yak, page }) => {
        await yak.open('automations/list');
        const box = page.getByTestId('automation-text');

        await box.fill('Tell me when a release goes out');
        await page.getByRole('button', { name: 'Flaky tests' }).click();
        await expect(page.getByTestId('automation-replace')).toContainText('Replace what you wrote?');
        await expect(box).toHaveValue('Tell me when a release goes out');

        await page.getByTestId('automation-replace-no').click();
        await expect(page.getByTestId('automation-replace')).toHaveCount(0);
        await expect(box).toHaveValue('Tell me when a release goes out');

        await page.getByRole('button', { name: 'Flaky tests' }).click();
        await page.getByTestId('automation-replace-yes').click();
        await expect(box).toHaveValue(/^Some of our tests fail and then pass on a re-run/);

        await page.getByRole('button', { name: 'Weekly digest' }).click();
        await expect(page.getByTestId('automation-replace')).toHaveCount(0);
        await expect(box).toHaveValue(/^Every Friday afternoon/);
    });

    test('shows only the name of a private automation of somebody else, without a link', async ({ yak, page }) => {
        await yak.open('automations/list');
        const row = page.getByTestId('automation-row').filter({ hasText: 'My review list' });

        await expect(row).toContainText('Private to');
        await expect(row.getByTestId('automation-link')).toHaveCount(0);
    });

    test('opens the page of an automation from its row', async ({ yak, page }) => {
        await yak.open('automations/list');
        yak.serve('automations/list');
        const id = idOf(yak, 'Dependency upgrades');
        yak.answer('GET', `/automations/${id}`, { json: {} });

        await page.getByTestId('automation-row').filter({ hasText: 'Dependency upgrades' }).getByTestId('automation-link').click();

        await yak.waitForSent('GET', `/automations/${id}`);
    });

    test('shows the run that is drawing, with its step, above the box', async ({ yak, page }) => {
        await yak.open('automations/list');
        const card = page.getByTestId('setup-run');

        await expect(card).toHaveCount(1);
        await expect(card).toHaveAttribute('data-state', 'drawing');
        await expect(card).toContainText('Drawing your automation');
        await expect(card).toContainText('Reading .github/workflows/ci.yml in acme/app');
        await expect(card.getByRole('link', { name: 'Watch it work' })).toHaveAttribute('href', /^\/threads\//);
    });

    test('keeps looking while a run draws, and shows the automation when it is there', async ({ yak, page }) => {
        await yak.open('automations/list');
        const drawn = yak.props.settingUp[0];
        yak.props.automations.push({ ...yak.props.automations.find((row: Row) => row.name === 'Trim CI run-time'), id: 'newone01', name: 'Keep CI fast', isDraft: true, isActive: false });
        yak.props.settingUp = [];

        await page.clock.fastForward(5_000);

        await expect(page.getByTestId('setup-run')).toHaveCount(0);
        await expect(page.getByTestId('automation-row').filter({ hasText: 'Keep CI fast' }).getByTestId('automation-status')).toHaveText('Not on yet');
        expect(drawn.state).toBe('drawing');
    });
});

test.describe('a setup run that waits or stopped', () => {
    test('says that it waits for a sandbox, and that another could not finish', async ({ yak, page }) => {
        await yak.open('automations/setting-up');
        const cards = page.getByTestId('setup-run');

        await expect(cards).toHaveCount(2);
        await expect(page.locator('[data-testid="setup-run"][data-state="waiting"]')).toContainText('Waiting for a sandbox');
        await expect(page.locator('[data-testid="setup-run"][data-state="waiting"]')).toContainText('People\u2019s threads go first');
        const failed = page.locator('[data-testid="setup-run"][data-state="failed"]');
        await expect(failed).toContainText('Setup could not finish');
        await expect(failed).toHaveAttribute('role', 'alert');
        await expect(failed.getByRole('link', { name: 'Open the thread' })).toHaveAttribute('href', /^\/threads\//);
    });
});

test.describe('on a narrower screen and with less motion', () => {
    test('fits 900 px in light and dark', async ({ yak, page }) => {
        await page.setViewportSize({ width: 900, height: 800 });
        await yak.open('automations/list');
        await expect(page.getByTestId('automation-list')).toBeVisible();
        expect(await isInsideTheScreen(page)).toBe(true);
        await page.emulateMedia({ colorScheme: 'dark' });
        expect(await isInsideTheScreen(page)).toBe(true);
    });

    test('moves nothing when the person asked for less motion', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await yak.open('automations/list');
        await expect(page.getByTestId('setup-run')).toBeVisible();

        const running = await page.evaluate(() => document.getAnimations().filter((animation) => animation.playState === 'running' && animation.effect?.getTiming().iterations === Infinity).length);

        expect(running).toBe(0);
    });
});
