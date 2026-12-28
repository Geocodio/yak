import { expect, savedPage, test } from '../support/yak.ts';

/** The server answers a request for the new-thread dialog's data with what the start screen holds. */
function dialogData(props: Record<string, unknown>): void {
    const { repos, picker, defaultRepo } = savedPage('home/start').props;
    props.newThread = { repos, picker, defaultRepo, lastPicks: null };
}

const version = { commit: '1a2b3c4d', url: 'https://github.com/Geocodio/yak/commit/1a2b3c4d5e6f', deployedAt: '2026-03-02T07:30:00Z' };

test.describe('on a wide screen', () => {
    test('the version stays at the bottom of every drawer and links to its commit', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 400 });
        await yak.open('shell/repositories', (props) => {
            props.version = version;
        });

        const line = page.getByTestId('sidebar-version');
        for (const section of ['threads', 'insights', 'settings', 'operations']) {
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

        await expect(page.getByTestId('section-panel-operations')).toBeVisible();
        await expect(page.getByTestId('sidebar-version')).toHaveCount(0);
    });

    test('the rail marks Home on home, and Threads elsewhere', async ({ yak, page }) => {
        await yak.open('home/start');

        await expect(page.getByTestId('rail-home')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('rail-threads')).not.toHaveAttribute('aria-current');
    });

    test('the rail switches between the thread list and the section drawers', async ({ yak, page }) => {
        await yak.open('shell/repositories');

        await expect(page.getByTestId('icon-rail')).toBeVisible();
        for (const section of ['threads', 'operations', 'insights', 'settings']) {
            await expect(page.getByTestId(`rail-${section}`)).toBeVisible();
        }
        await expect(page.getByTestId('ask-yak')).toBeVisible();
        await expect(page.getByTestId('rail-home')).toHaveAttribute('href', /\/$/);
        await expect(page.getByTestId('mobile-nav-trigger')).toBeHidden();

        // The drawer of the open page shows the running previews that the server counted.
        await expect(page.getByTestId('section-panel-operations')).toBeVisible();
        await expect(page.getByTestId('section-panel-operations')).toContainText('3 running');

        const drawers = {
            operations: ['Repositories', 'Deployments', 'PR reviews'],
            insights: ['Analytics', 'Costs', 'Health', 'System'],
            settings: ['Prompts', 'Skills', 'Connections', 'Account', 'Agent', 'Workspace'],
        };
        for (const [section, labels] of Object.entries(drawers)) {
            await page.getByTestId(`rail-${section}`).click();
            const panel = page.getByTestId(`section-panel-${section}`);
            await expect(panel).toBeVisible();
            for (const label of labels) {
                await expect(panel.getByText(label, { exact: true }).first()).toBeVisible();
            }
        }
        await expect(page.getByTestId('section-panel-settings').locator('a[href="/channels"]')).toBeVisible();
        await expect(page.getByTestId('section-panel-settings').getByText('System', { exact: true })).toHaveCount(0);
        await expect(page.getByText('Your profile, prompts')).toHaveCount(0);

        await page.getByTestId('rail-threads').click();
        await expect(page.getByTestId('thread-list-panel')).toBeVisible();

        await page.getByTestId('rail-operations').click();
        await page.getByTestId('section-panel-collapse').click();
        await expect(page.getByTestId('sidebar-panel')).toHaveAttribute('aria-hidden', 'true');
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

    test('Observations has its own place in the rail below Automations and needs no section panel', async ({ yak, page }) => {
        await yak.open('observations/timeline');

        await expect(page.getByTestId('rail-observations')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('sidebar-panel')).toHaveAttribute('aria-hidden', 'true');

        const order = await page.getByTestId('icon-rail').locator('a[data-testid^="rail-"], button[data-testid^="rail-"]').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-testid')));
        expect(order.slice(0, 7)).toEqual(['rail-home', 'rail-threads', 'rail-ideas', 'rail-automations', 'rail-observations', 'rail-insights', 'rail-operations']);

        await page.getByTestId('rail-operations').click();
        await expect(page.getByTestId('section-panel-operations')).toBeVisible();
        await expect(page.getByTestId('section-panel-operations').locator('a[href="/observations"]')).toHaveCount(0);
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

    for (const section of ['threads', 'operations']) {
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
        // The threads have their own tab in the bar, so More starts at the next section.
        await expect(page.getByTestId('section-panel-operations')).toBeVisible();
        await page.getByTestId('mobile-section-threads').click();
        await expect(drawer.getByTestId('thread-list-panel')).toBeVisible();
        await expect(page.getByTestId('mobile-nav-user')).toBeVisible();
        await expect(drawer.getByTestId('sidebar-version')).toBeInViewport({ ratio: 1 });
        await page.getByTestId('mobile-section-insights').click();
        await expect(drawer.locator('a[href="/health"]')).toBeVisible();
        await page.getByTestId('mobile-section-operations').click();
        await expect(page.getByTestId('section-panel-operations')).toBeVisible();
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
