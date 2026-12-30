import { expect, savedPage, test, type Yak } from '../support/yak.ts';

/** The server answers a request for the new-thread dialog's data with what the start screen holds. */
function dialogData(props: Record<string, unknown>): void {
    const { repos, picker, defaultRepo } = savedPage('home/start').props;
    props.newThread = { repos, picker, defaultRepo, lastPicks: null };
}

const version = { commit: '1a2b3c4d', url: 'https://github.com/Geocodio/yak/commit/1a2b3c4d5e6f', deployedAt: '2026-03-02T07:30:00Z' };

/** An element that a page of Settings shows once its deferred props are there. */
const LOADED = { 'add-computer': 'add-computer', 'routing-heading': 'routing', 'awake-heading': 'routing' } as const;

/** Serves a saved page whose deferred props wait until the test releases them. */
function holdDeferred(yak: Yak, name: string, deferred: readonly string[]): { path: string; isAsked: () => boolean; release: () => void } {
    const saved = yak.serve(name);
    const path = new URL(saved.url, 'http://yak.test').pathname;
    const data = Object.fromEntries(deferred.map((prop) => [prop, saved.props[prop]]));
    deferred.forEach((prop) => delete saved.props[prop]);
    saved.deferredProps = { default: [...deferred] };
    let isAsked = false;
    let release = () => {};
    const released = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', path, async (_sent, headers) => {
        if (headers['x-inertia-partial-data'] !== undefined) {
            isAsked = true;
            await released;
            Object.assign(saved.props, data);
        }
    });

    return { path, isAsked: () => isAsked, release: () => release() };
}

test.describe('on a wide screen', () => {
    test('the version stays at the bottom of every drawer and links to its commit', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 400 });
        await yak.open('shell/repositories', (props) => {
            props.version = version;
        });

        const line = page.getByTestId('sidebar-version');
        for (const section of ['threads', 'settings']) {
            await page.getByTestId(`rail-${section}`).click();
            await expect(line).toHaveText('1a2b3c4d· deployed 2 hours ago');
            await expect(line).toBeInViewport({ ratio: 1 });
        }
        await expect(line).toHaveAttribute('title', /^Deployed Monday, March 2, 2026/);
        await expect(line.getByRole('link', { name: /on GitHub/ })).toHaveAttribute('href', version.url);
        await expect(line.getByRole('link', { name: /deployed/ })).toHaveAttribute('href', '/changelog');
        // A drawer that is longer than the screen scrolls above the line.
        await line.getByRole('link', { name: /on GitHub/ }).click({ trial: true });

        await page.getByTestId('section-panel-collapse').click();
        await expect(page.getByTestId('sidebar-panel')).toHaveAttribute('aria-hidden', 'true');
    });

    test('the sidebar has no version line when the server sends none', async ({ yak, page }) => {
        await yak.open('shell/repositories');

        await expect(page.getByTestId('section-panel-settings')).toBeVisible();
        await expect(page.getByTestId('sidebar-version')).toHaveCount(0);
    });

    test('the rail marks Home on home, and Threads elsewhere', async ({ yak, page }) => {
        await yak.open('home/start');

        await expect(page.getByTestId('rail-home')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('rail-threads')).not.toHaveAttribute('aria-current');
    });

    test('the rail switches between the thread list and the settings', async ({ yak, page }) => {
        await yak.open('shell/repositories');

        await expect(page.getByTestId('icon-rail')).toBeVisible();
        await expect(page.getByTestId('rail-threads')).toBeVisible();
        await expect(page.getByTestId('rail-settings')).toHaveAttribute('aria-current', 'true');
        await expect(page.getByTestId('ask-yak')).toBeVisible();
        await expect(page.getByTestId('rail-home')).toHaveAttribute('href', /\/$/);
        await expect(page.getByTestId('mobile-nav-trigger')).toBeHidden();

        const panel = page.getByTestId('section-panel-settings');
        for (const label of ['Account', 'Agent', 'Code', 'Workspace', 'Insights']) {
            await expect(panel.getByText(label, { exact: true })).toBeVisible();
        }
        await expect(panel.getByTestId('settings-nav-repositories')).toHaveAttribute('aria-current', 'page');
        // The list shows the running previews that the server counted.
        await expect(panel.getByTestId('settings-nav-deployments')).toContainText('3 running');

        await page.getByTestId('rail-threads').click();
        await expect(page.getByTestId('thread-list-panel')).toBeVisible();

        await page.getByTestId('rail-settings').click();
        await page.getByTestId('section-panel-collapse').click();
        await expect(page.getByTestId('sidebar-panel')).toHaveAttribute('aria-hidden', 'true');
    });

    test('every page of Settings has an icon of its own', async ({ yak, page }) => {
        await yak.open('settings/people');

        const icons = await page.locator('[data-testid^="settings-nav-"] > svg, [data-testid^="rail-"] > svg').evaluateAll((nodes) => nodes.map((node) => node.innerHTML));
        expect(icons.length).toBeGreaterThan(25);
        expect(new Set(icons).size).toBe(icons.length);
    });

    test('the settings search finds pages and their sections', async ({ yak, page }) => {
        yak.serve('settings/limits');
        await yak.open('settings/people');

        const search = page.getByTestId('settings-search');
        const panel = page.getByTestId('section-panel-settings');
        await search.fill('budget');
        await expect(panel.getByTestId('settings-search-row-limits-spend')).toHaveAttribute('href', '/settings/limits#limits-spend');
        await expect(panel.getByTestId('settings-nav-costs')).toBeVisible();
        await expect(panel.getByTestId('settings-nav-profile')).toHaveCount(0);

        await search.fill('automations');
        await expect(panel.getByTestId('settings-nav-automations')).toBeVisible();

        await search.fill('zebra');
        await expect(panel.getByTestId('settings-search-empty')).toContainText('No settings match "zebra"');
        await panel.getByRole('button', { name: 'Clear search' }).click();
        await expect(search).toBeFocused();
        await expect(panel.getByTestId('settings-nav-profile')).toBeVisible();

        await search.fill('zebra');
        await search.press('Escape');
        await expect(search).toHaveValue('');

        await search.fill('tasks and spend');
        await search.press('Enter');
        await expect(page).toHaveURL(/\/settings\/limits#limits-spend$/);
        await expect(page.locator('#limits-spend')).toBeInViewport();
        await expect(search).toHaveValue('');
    });

    for (const [query, name, sectionId, deferred] of [
        ['add a computer', 'settings/devices', 'add-computer', ['devices']],
        ['routing', 'settings/claude-accounts-routing', 'routing-heading', ['accounts', 'yakAccounts', 'routing']],
        // This section is there from the start, and the deferred sections push it down.
        ['awake share', 'settings/claude-accounts-routing', 'awake-heading', ['accounts', 'yakAccounts', 'routing']],
    ] as const) {
        for (const way of ['the settings search', 'its own address'] as const) {
            test(`${way} scrolls to ${sectionId} once its page has loaded`, async ({ yak, page }) => {
                await page.setViewportSize({ width: 1280, height: 500 });
                const hold = holdDeferred(yak, name, deferred);
                const address = `${hold.path}#${sectionId}`;

                if (way === 'its own address') {
                    await yak.open('settings/people', undefined, address);
                } else {
                    await yak.open('settings/people');
                    await page.getByTestId('settings-search').fill(query);
                    await page.getByTestId(`settings-search-row-${sectionId}`).click();
                }
                await expect(page).toHaveURL(new RegExp(`${address}$`));
                await expect.poll(hold.isAsked).toBe(true);
                hold.release();

                await expect(page.getByTestId(LOADED[sectionId])).toBeVisible();
                await expect(page.locator(`#${sectionId}`)).toBeInViewport();
            });
        }
    }

    test('a section that loads late does not move the page of somebody who scrolls', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 500 });
        const hold = holdDeferred(yak, 'settings/claude-accounts-routing', ['accounts', 'yakAccounts', 'routing']);
        await yak.open('settings/people', undefined, `${hold.path}#routing-heading`);
        await expect.poll(hold.isAsked).toBe(true);

        await page.getByTestId('settings-title').hover();
        // The browser delivers a wheel turn after the call returns.
        const turned = page.evaluate(() => new Promise<void>((resolve) => window.addEventListener('wheel', () => resolve(), { once: true })));
        await page.mouse.wheel(0, 10);
        await turned;
        hold.release();

        await expect(page.getByTestId('routing')).toBeVisible();
        await expect(page.locator('#routing-heading')).not.toBeInViewport();
    });

    test('the settings search ends when you pick the page that is open', async ({ yak, page }) => {
        await yak.open('settings/profile');
        const search = page.getByTestId('settings-search');

        await search.fill('profile');
        await search.press('Enter');
        await expect(search).toHaveValue('');
        await expect(page.getByTestId('settings-nav-people')).toBeVisible();

        await search.fill('profile');
        await page.getByTestId('settings-nav-profile').click();
        await expect(search).toHaveValue('');
        await expect(page.getByTestId('settings-nav-people')).toBeVisible();
    });

    test('the settings search leaves out what only admins can open', async ({ yak, page }) => {
        await yak.open('settings/profile', (props) => {
            (props.auth as { user: { isAdmin: boolean } }).user.isAdmin = false;
        });

        await expect(page.getByTestId('settings-nav-profile')).toBeVisible();
        await expect(page.getByTestId('settings-nav-people')).toHaveCount(0);
        await page.getByTestId('settings-search').fill('budget');
        await expect(page.getByTestId('settings-nav-costs')).toBeVisible();
        await expect(page.getByTestId('settings-nav-limits')).toHaveCount(0);

        // Members can open Claude accounts, but not its section about sandboxes.
        await page.getByTestId('settings-search').fill('routing');
        await expect(page.getByTestId('settings-search-row-routing-heading')).toBeVisible();
        await page.getByTestId('settings-search').fill('awake share');
        await expect(page.getByTestId('settings-search-empty')).toBeVisible();
    });

    test('the open page is in view in the settings list on a low screen', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 500 });
        await yak.open('threads/log');

        await expect(page.getByTestId('settings-nav-thread-log')).toBeInViewport();
    });

    for (const name of ['settings/profile', 'settings/people', 'settings/connections', 'settings/skills', 'settings/costs', 'usage-limits/index', 'settings/health', 'system/servers', 'threads/log', 'repositories/index', 'deployments/index', 'pr-reviews/index', 'analytics/index']) {
        test(`the title of ${name} is at the place that every page of Settings has`, async ({ yak, page }) => {
            await page.setViewportSize({ width: 1440, height: 900 });
            await yak.open(name);

            const title = page.getByTestId('settings-title').getByRole('heading', { level: 1 });
            await expect(title).toBeVisible();
            expect((await title.boundingBox())?.x).toBe(385);
            expect((await page.getByTestId('settings-column').boundingBox())?.width).toBe(1087);
        });
    }

    test('the Linear page is as wide as the other forms', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('settings/linear');

        await expect(page.getByTestId('linear-settings')).toBeVisible();
        expect((await page.getByTestId('linear-settings').boundingBox())?.width).toBe(720);
    });

    test('the settings pages sit inside the shell with a Settings breadcrumb', async ({ yak, page }) => {
        await yak.open('shell/claude-accounts');

        await expect(page.getByTestId('rail-settings')).toBeVisible();
        await expect(page.getByTestId('section-panel-settings')).toBeVisible();
        await expect(page.getByTestId('page-header-crumbs')).toContainText('Claude accounts');
        await expect(page.getByText('Back to Yak')).toHaveCount(0);
    });

    test('Automations has its own place in the rail and needs no section panel', async ({ yak, page }) => {
        await yak.open('shell/automations');

        await expect(page.getByTestId('rail-automations')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('sidebar-panel')).toHaveAttribute('aria-hidden', 'true');
        await expect(page.getByTestId('automation-describe')).toBeVisible();
    });

    test('Observations has its own place in the rail below Automations and keeps the thread list', async ({ yak, page }) => {
        await yak.open('observations/timeline');

        await expect(page.getByTestId('rail-observations')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('rail-threads')).not.toHaveAttribute('aria-current', 'true');
        await expect(page.getByTestId('sidebar-panel')).not.toHaveAttribute('aria-hidden', 'true');

        const order = await page.getByTestId('icon-rail').locator('a[data-testid^="rail-"], button[data-testid^="rail-"]').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-testid')));
        expect(order.slice(0, 8)).toEqual(['rail-home', 'rail-threads', 'rail-reviews', 'rail-ideas', 'rail-automations', 'rail-observations', 'rail-changelog', 'rail-settings']);

        await page.getByTestId('rail-settings').click();
        await expect(page.getByTestId('section-panel-settings')).toBeVisible();
        await expect(page.getByTestId('section-panel-settings').locator('a[href^="/observations"]')).toHaveCount(0);
    });

    test('the sidebar button opens the new thread dialog and keeps the page', async ({ yak, page }) => {
        await yak.open('home/start', dialogData);

        await page.getByTestId('new-thread').click();

        await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
        expect(new URL(page.url()).pathname).toBe('/');
    });

    test('the new thread dialog and its prompt survive a full reload of the thread page', async ({ yak, page }) => {
        await yak.open('thread/working', dialogData);
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await page.getByTestId('new-thread').click();
        await page.getByTestId('start-thread-description').fill('Fix the flaky checkout test');

        // A full reload leaves out optional props, as the server does.
        delete yak.props.newThread;
        const reloaded = page.waitForResponse((response) => new URL(response.url()).pathname === '/threads/thread01');
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'reloaded' });
        await reloaded;
        // The reloaded props reach the screen on the next frames.
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));

        await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
        await expect(page.getByTestId('start-thread-description')).toHaveValue('Fix the flaky checkout test');
    });

    test('the prompt typed on the start screen is waiting in the new thread dialog', async ({ yak, page }) => {
        await yak.open('home/start', dialogData);
        await page.getByTestId('start-thread-description').fill('Fix the flaky checkout test');
        await page.reload();

        await page.getByTestId('new-thread').click();

        await expect(page.getByTestId('new-thread-dialog').getByTestId('start-thread-description')).toHaveValue('Fix the flaky checkout test');
    });

    test('the search button opens the command palette', async ({ yak, page }) => {
        await yak.open('threads/new');

        await expect(page.getByTestId('thread-search')).toHaveCount(0);
        await page.getByTestId('thread-search-button').click();

        await expect(page.getByTestId('app-palette')).toBeVisible();
    });

    test('a row says nothing of who can read the thread, and its tooltip does', async ({ yak, page }) => {
        await yak.open('threads/new', (props) => {
            props.threadList.threads.find((row: { id: string }) => row.id === 'unread01').isPrivate = false;
        });
        const tip = page.getByRole('tooltip');

        for (const [id, visibility] of [['alone01', 'Private'], ['shared01', 'Shared with some people'], ['unread01', 'Shared with the team']]) {
            await expect(page.getByTestId(`thread-row-${id}`)).not.toContainText(/Private|Shared with/);
            await page.getByTestId(`thread-title-${id}`).hover();
            await expect(tip.getByRole('definition').filter({ hasText: /^(Private|Shared)/ })).toHaveText(visibility);
            await page.mouse.move(900, 600);
            await expect(tip).toHaveCount(0);
        }
    });

    test('the list has its name, the search and New in one line, and the button that hides it shows to a pointer or a key', async ({ yak, page }) => {
        await yak.open('threads/new');
        const middle = async (testId: string) => page.getByTestId(testId).evaluate((element) => { const { top, height } = element.getBoundingClientRect(); return Math.round(top + height / 2); });
        const hide = page.getByTestId('collapse-thread-list');
        const line = await middle('thread-view-menu');

        expect(await middle('thread-search-button')).toBe(line);
        expect(await middle('new-thread')).toBe(line);
        await expect(page.getByRole('button', { name: 'New thread', exact: true }).first()).toHaveText('New');
        await page.mouse.move(900, 600);
        await expect(hide).toHaveCSS('opacity', '0');
        await page.getByTestId('thread-view-menu').hover();
        await expect(hide).toHaveCSS('opacity', '1');
        await page.mouse.move(900, 600);
        await expect(hide).toHaveCSS('opacity', '0');
        await page.getByTestId('thread-view-menu').focus();
        await page.keyboard.press('Tab');
        await expect(hide).toBeFocused();
        await expect(hide).toHaveCSS('opacity', '1');
    });

    test('a wide window gives the list more room', async ({ yak, page }) => {
        await yak.open('threads/new');
        const panel = page.getByTestId('sidebar-panel');

        await page.setViewportSize({ width: 1440, height: 900 });
        await expect(panel).toHaveCSS('width', '300px');
        await page.setViewportSize({ width: 1920, height: 1080 });
        await expect(panel).toHaveCSS('width', '360px');
    });

    test('a collapsed thread panel reopens from the rail and with the bracket key', async ({ yak, page }) => {
        await yak.open('threads/new');
        const panel = page.getByTestId('sidebar-panel');

        await expect(page.getByTestId('show-threads')).toHaveCount(0);
        await page.getByTestId('collapse-thread-list').click();
        await expect(panel).toHaveAttribute('aria-hidden', 'true');
        await page.getByTestId('show-threads').click();
        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');

        await page.keyboard.press('[');
        await expect(panel).toHaveAttribute('aria-hidden', 'true');
        await page.keyboard.press('[');
        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
    });
});

test.describe('beside a thread', () => {
    test('a docked panel leaves only the rail', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        const panel = page.getByTestId('sidebar-panel');

        await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
        await page.getByTestId('thread-dock-toggle-preview').click();

        await expect(page.getByTestId('icon-rail')).toBeVisible();
        await expect(panel).toHaveAttribute('aria-hidden', 'true');
    });

    test('the handle on the divider gives the conversation its full width back', async ({ yak, page }) => {
        await yak.open('thread/shell-stack');
        const conversation = page.getByTestId('thread-conversation');

        await page.getByTestId('thread-dock-toggle-preview').click();
        await expect(page.getByTestId('thread-dock')).toHaveAttribute('data-open', 'true');
        await expect.poll(async () => (await conversation.boundingBox())?.width).toBe(380);
        await page.getByRole('button', { name: 'Show full thread' }).click();

        await expect(page.getByTestId('thread-dock')).toHaveCount(0);
        await expect(page.getByTestId('thread-dock-toggle-preview')).toHaveAttribute('aria-pressed', 'false');
        await expect.poll(async () => (await conversation.boundingBox())?.width).toBeGreaterThan(600);
        await expect.poll(() => new URL(page.url()).hash).toBe('');
    });

    for (const section of ['threads', 'settings']) {
        test(`the ${section} rail button opens the sidebar over a docked panel`, async ({ yak, page }) => {
            await yak.open('thread/shell-stack');
            const panel = page.getByTestId('sidebar-panel');

            await page.getByTestId('thread-dock-toggle-preview').click();
            await expect(panel).toHaveAttribute('aria-hidden', 'true');
            await page.getByTestId(`rail-${section}`).click();

            await expect(panel).toBeVisible();
            await expect(panel).not.toHaveAttribute('aria-hidden', 'true');
        });
    }

    test.describe('at laptop width', () => {
        test.use({ viewport: { width: 1100, height: 800 } });

        test('the overview rail floats over the open view behind a header toggle', async ({ yak, page }) => {
            await yak.open('thread/shell-stack');

            await page.getByTestId('thread-dock-toggle-preview').click();
            await expect(page.getByTestId('thread-sidebar')).toHaveJSProperty('inert', true);
            await page.getByTestId('thread-rail-toggle').click();

            await expect(page.getByTestId('thread-sidebar')).toBeVisible();
            await expect(page.getByTestId('thread-sidebar')).toHaveJSProperty('inert', false);
        });
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('the sidebar folds into a tab bar and a navigation drawer', async ({ yak, page }) => {
        // The tab bar loads its pages in the background when it mounts, so the page it leads to must be there first.
        yak.serve('shell/repositories');
        await yak.open('threads/new', (props) => {
            props.version = version;
        });

        await expect(page.getByTestId('sidebar')).toBeHidden();
        await expect(page.getByTestId('mobile-tab-bar')).toBeVisible();
        await expect(page.getByTestId('mobile-tab-tasks')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('mobile-tab-reviews')).toBeVisible();
        await expect(page.getByTestId('tab-new-task')).toBeVisible();
        // Every other page has the bar, so only a thread has the button in its header.
        await expect(page.getByTestId('mobile-nav-toggle')).toHaveCount(0);
        await expect(page.getByTestId('mobile-nav')).toHaveCount(0);

        await page.getByTestId('mobile-nav-trigger').click();
        const drawer = page.getByTestId('mobile-nav');
        await expect(page.getByTestId('mobile-section-switcher')).toBeVisible();
        // The threads have their own tab in the bar, so More starts at the settings, below the pages that the rail holds on a wide screen.
        await expect(page.getByTestId('section-panel-settings')).toBeVisible();
        for (const label of ['Ideas', 'Automations', 'Observations']) {
            await expect(drawer.getByRole('link', { name: label, exact: true })).toBeInViewport();
        }
        await page.getByTestId('mobile-section-threads').click();
        await expect(drawer.getByTestId('thread-list-panel')).toBeVisible();
        await expect(page.getByTestId('mobile-nav-user')).toBeVisible();
        await expect(drawer.getByTestId('sidebar-version')).toBeInViewport({ ratio: 1 });
        await page.getByTestId('mobile-section-settings').click();
        await expect(drawer.locator('a[href="/health"]')).toBeVisible();
        await drawer.locator('a[href="/repos"]').click();

        await expect(page.getByTestId('mobile-nav')).toHaveCount(0);
        await expect(page.getByTestId('mobile-tab-tasks')).not.toHaveAttribute('aria-current', 'page');
        expect(new URL(page.url()).pathname).toBe('/repos');
    });

    test('the drawer leads to the Linear tickets only for a person who has a list', async ({ yak, page }) => {
        await yak.open('shell/repositories');
        await page.getByTestId('mobile-nav-trigger').click();
        await expect(page.getByTestId('mobile-nav-changelog')).toBeVisible();
        await expect(page.getByTestId('mobile-nav-linear')).toHaveCount(0);

        await yak.open('shell/repositories', (props) => {
            props.nav = { ...(props.nav as object), hasLinearTickets: true };
        });
        await page.getByTestId('mobile-nav-trigger').click();
        await expect(page.getByTestId('mobile-nav-linear')).toHaveAttribute('href', /\/threads\/new#linear-tickets$/);

        // The second tap does not change the address, so the tap itself has to close the drawer.
        await yak.open('threads/new', (props) => {
            props.nav = { ...(props.nav as object), hasLinearTickets: true };
        });
        for (const tap of ['first', 'second']) {
            await page.getByTestId('mobile-nav-trigger').click();
            await page.getByTestId('mobile-nav-linear').click();
            await expect(page.getByTestId('mobile-nav'), `${tap} tap`).toHaveCount(0);
        }
    });

    test('the first Escape in the settings search clears it, and the next one closes the drawer', async ({ yak, page }) => {
        await yak.open('settings/profile');
        await page.getByTestId('mobile-nav-trigger').click();
        const drawer = page.getByTestId('mobile-nav');
        const search = drawer.getByTestId('settings-search');

        await search.fill('budget');
        await search.press('Escape');
        await expect(search).toHaveValue('');
        await expect(drawer.getByTestId('settings-nav-profile')).toBeVisible();

        await search.press('Escape');
        await expect(drawer).toHaveCount(0);
    });

    for (const [name, isDesktopSession] of [['inside the Mac app', true], ['in a browser', false]] as const) {
        test(`the Log out row is ${isDesktopSession ? 'absent' : 'present'} ${name}`, async ({ yak, page }) => {
            await yak.open('shell/repositories', (props) => {
                props.isDesktopSession = isDesktopSession;
            });
            await page.getByTestId('mobile-nav-trigger').click();

            await expect(page.getByTestId('mobile-nav-user')).toBeVisible();
            await expect(page.getByRole('button', { name: 'Log out' })).toHaveCount(isDesktopSession ? 0 : 1);
        });
    }

    test('New thread in the bar opens the new thread sheet from any page', async ({ yak, page }) => {
        await yak.open('shell/repositories', dialogData);

        await page.getByTestId('tab-new-task').click();

        await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
        await expect(page.getByTestId('start-thread-description')).toBeVisible();
    });
});
