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

test('the navigation counts what needs the person until nothing does', async ({ yak, page }) => {
    await yak.open('automations/list', (props) => {
        props.automationCount = 2;
    });
    await expect(page.getByTestId('rail-automations-badge')).toHaveText('2');
    await expect(page.getByRole('link', { name: 'Automations, 2 waiting' })).toBeVisible();

    yak.props.automationCount = 0;
    await page.clock.runFor(15_000);
    await expect(page.getByTestId('rail-automations-badge')).toHaveCount(0);
});

test('a phone marks More and counts beside Automations', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 780 });
    await yak.open('automations/empty', (props) => {
        props.automationCount = 1;
    });
    await expect(page.getByTestId('mobile-more-dot')).toBeVisible();
    await page.getByTestId('mobile-nav-trigger').click();
    await expect(page.getByRole('dialog').getByRole('link', { name: 'Automations 1 needs you' })).toBeVisible();
});

test.describe('a team that has made no automation', () => {
    test('asks what to keep an eye on, shows the herd, and lists what Yak already does', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await expect(page.getByTestId('automations-empty')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'What do you want to keep an eye on?' })).toBeVisible();
        await expect(page.getByTestId('automation-goal')).toHaveText(['Keep the code healthy', 'Long campaigns', 'Act like a user', 'Reliability and cost', 'Keep the team in the loop', 'Help Yak work better']);
        await expect(page.getByTestId('automation-idea')).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Yak already does these' })).toBeVisible();
        await expect(page.getByTestId('automation-row').first()).toContainText('Built in');
        await expect(page.getByTestId('automation-set-up')).toBeDisabled();
    });

    test('a yak shows its ideas, and an idea writes its sentence into the box and sends nothing', async ({ yak, page }) => {
        await yak.open('automations/empty');
        const goal = page.getByRole('button', { name: 'Act like a user' });

        await goal.click();
        await expect(goal).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('automation-idea').first()).toContainText('First-day user');
        await page.getByTestId('automation-idea').filter({ hasText: 'README setup' }).click();

        await expect(page.getByTestId('automation-text')).toHaveValue(/^Once a month, set the project up from scratch using only the README/);
        await expect(page.getByTestId('automation-text')).toBeFocused();
        await expect(page.getByTestId('automation-set-up')).toBeEnabled();
        expect(yak.sentTo('POST', '/automations/setup')).toHaveLength(0);

        await goal.click();
        await expect(page.getByTestId('automation-idea')).toHaveCount(0);
    });

    test('the search looks through the ideas of every yak, and a yak ends it', async ({ yak, page }) => {
        await yak.open('automations/empty');

        await page.getByRole('button', { name: 'Long campaigns' }).click();
        await page.getByTestId('automation-library-search').fill('readme');
        await expect(page.getByTestId('automation-idea')).toHaveText([/README setup/]);

        await page.getByTestId('automation-library-search').fill('nothing like this');
        await expect(page.getByTestId('automation-library-empty')).toBeVisible();

        await page.getByRole('button', { name: 'Long campaigns' }).click();
        await expect(page.getByTestId('automation-library-search')).toHaveValue('');
        await expect(page.getByTestId('automation-idea').first()).toContainText('Migration, one step a day');
    });

    test('a screen reader hears how many ideas there are, not every idea', async ({ yak, page }) => {
        await yak.open('automations/empty');
        const announcement = page.getByTestId('automation-library').getByRole('status');
        const search = page.getByTestId('automation-library-search');

        await expect(announcement).toBeEmpty();
        await page.getByRole('button', { name: 'Act like a user' }).click();
        await expect(announcement).toHaveText('6 ideas');
        await search.fill('readme');
        await expect(announcement).toHaveText('1 idea');
        await search.fill('nothing like this');
        await expect(announcement).toHaveText('No idea matches');
        await expect(page.getByTestId('automation-library').locator('[aria-live]')).toHaveCount(0);
    });

    test('only the page inside the app scrolls, never the window', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 720 });
        await yak.open('automations/list');
        await expect(page.getByTestId('automation-library')).toBeAttached();

        expect(await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight)).toBe(0);
    });

    test('the ideas of a picked yak come into view on a small laptop screen', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 720 });
        await yak.open('automations/list');
        await page.getByTestId('automation-library-search').scrollIntoViewIfNeeded();

        await page.getByRole('button', { name: 'Reliability and cost' }).click();
        await expect(page.getByTestId('automation-idea').last()).toBeInViewport({ ratio: 1 });
    });

    test('the ideas of a typed search come into view on a small laptop screen', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 720 });
        await yak.open('automations/list');
        // The search field is at the bottom edge of the screen, so its ideas open below it.
        await page.getByTestId('automation-library-search').evaluate((field) => field.scrollIntoView({ block: 'end' }));
        await expect(page.getByTestId('automation-goal').first()).not.toBeInViewport();

        await page.getByTestId('automation-library-search').pressSequentially('cloud bill');
        await expect(page.getByTestId('automation-idea')).toHaveText([/Cloud bill/]);
        await expect(page.getByTestId('automation-idea')).toBeInViewport({ ratio: 1 });
        await expect(page.getByTestId('automation-library-search')).toBeInViewport({ ratio: 1 });
    });

    test('a yak plays its move when somebody points at it, and stands still for less motion', async ({ yak, page }) => {
        await yak.open('automations/empty');
        const goal = page.getByRole('button', { name: 'Reliability and cost' });
        const picture = goal.getByTestId('herd-yak');
        const drawing = () => picture.innerHTML();
        await expect.poll(drawing).not.toBe('');
        const still = await drawing();

        await page.emulateMedia({ reducedMotion: 'reduce' });
        await goal.hover();
        await page.getByTestId('automation-text').hover();
        await expect(picture).not.toHaveAttribute('data-moving');
        expect(await drawing()).toBe(still);

        await page.emulateMedia({ reducedMotion: 'no-preference' });
        await goal.hover();
        await expect(picture).toHaveAttribute('data-moving', 'true');
        await expect.poll(drawing).not.toBe(still);
        await expect(picture).not.toHaveAttribute('data-moving');
    });

    test('a yak that hops does not wave', async ({ yak, page }) => {
        await yak.open('automations/list');

        for (const kind of ['plain', 'health']) {
            const picture = page.locator(`[data-testid="herd-yak"][data-kind="${kind}"]`).first();
            // The highest the arm comes, in degrees: it turns around the right shoulder, and hangs at 0.
            await picture.evaluate((drawing) => {
                new MutationObserver(() => {
                    const angle = Math.abs(Number(/rotate\((\S+) 18 -28\.4\)/.exec(drawing.innerHTML)?.[1]));
                    (drawing as SVGElement).dataset.highest = String(Math.max(angle, Number((drawing as SVGElement).dataset.highest ?? 0)));
                }).observe(drawing, { subtree: true, attributes: true, attributeFilter: ['transform'] });
            });
            await picture.hover();
            await expect(picture).toHaveAttribute('data-moving', 'true');
            await expect(picture).not.toHaveAttribute('data-moving');
            expect(Number(await picture.getAttribute('data-highest'))).toBeLessThan(45);
        }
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

    test('shows the yak that does the work, and a sleeping one for work that is paused or off', async ({ yak, page }) => {
        await yak.open('automations/list');
        const worker = (name: string) => page.getByTestId('automation-row').filter({ hasText: name }).getByTestId('herd-yak');

        await expect(worker('Trim CI run-time')).toHaveAttribute('data-kind', 'health');
        await expect(worker('Release checklist')).toHaveAttribute('data-kind', 'team');
        await expect(worker('Pest migration')).toHaveAttribute('data-kind', 'sleep');
        await expect(worker('Repair broken previews')).toHaveAttribute('data-kind', 'sleep');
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
        await page.getByTestId('automation-library-search').fill('ci run-time');
        await page.getByTestId('automation-idea').click();
        await expect(page.getByTestId('automation-replace')).toContainText('Replace what you wrote?');
        await expect(page.getByTestId('automation-replace-no')).toBeFocused();
        await expect(box).toHaveValue('Tell me when a release goes out');

        await page.getByTestId('automation-replace-no').click();
        await expect(page.getByTestId('automation-replace')).toHaveCount(0);
        await expect(box).toHaveValue('Tell me when a release goes out');

        await page.getByTestId('automation-idea').click();
        await page.getByTestId('automation-replace-yes').click();
        await expect(box).toHaveValue(/^Our CI keeps getting slower/);

        await page.getByTestId('automation-library-search').fill('weekly digest');
        await page.getByTestId('automation-idea').click();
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
