import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

/* The servers page of the System section, from the pages that tests/Feature/Pages/ServersPagesTest.php saved. */

/** Records which panels the page asks for, with their parameters, and answers each with a small table. */
function panels(yak: Yak): () => string[] {
    yak.answer('GET', /\/api\/v2\/panels\//, (sent) => {
        const id = sent.path.split('/').pop() as string;

        return { json: { id, kind: 'table', title: id, columns: [], rows: [], span: 2 } };
    });

    return () => [...new Set(yak.sentTo('GET', /\/api\/v2\/panels\//).map((sent) => [sent.path.split('/').pop(), sent.query.server ?? sent.query.service].filter(Boolean).join(' ')))].sort();
}

const card = (page: Page) => page.getByTestId('servers-page');
const retryPath = /\/system\/servers\/runner-1\/copies\/\d+\/retry/;
const bootstrapPath = '/telemetry-ui/api/v2/bootstrap';
const staleLine = 'Yak could not load the newest values.';

/** The values, tabs and menu of a server, which need nothing from telemetry. */
async function showsValues(page: Page): Promise<void> {
    await expect(page.getByRole('heading', { level: 2, name: 'Servers', exact: true })).toBeVisible();
    await expect(page.getByTestId('server-tabs')).toBeVisible();
    await expect(card(page)).toContainText('47%');
    await expect(page.getByTestId('templates')).toContainText('3 of 4 are ready');
    await expect(page.getByTestId('system-nav').getByRole('link', { name: 'Servers' })).toBeVisible();
}

test('one server shows its values, charts and log, without tabs, list or the word runner', async ({ yak, page }) => {
    const asked = panels(yak);
    await yak.open('system/servers-one');

    await expect(page.getByRole('heading', { level: 2, name: 'Server', exact: true })).toBeVisible();
    await expect(page.getByTestId('server-card')).toContainText('3 of 10 sandboxes awake');
    await expect(page.getByTestId('server-tabs')).toHaveCount(0);
    await expect(page.getByTestId('server-local')).toHaveCount(0);
    await expect(page.getByTestId('awake-sandboxes')).toBeVisible();
    await expect(card(page)).toContainText('You can add a server that only runs sandboxes. Yak can run Yak checks and threads there.');
    await expect(card(page).getByRole('link', { name: 'How to add a server' })).toHaveAttribute('href', /#add-a-sandbox-server$/);
    await expect.poll(asked).toEqual(['main-server-log', 'server-cpu local', 'server-disk local', 'server-memory local', 'server-network local', 'system-filesystem Yak', 'system-memory Yak', 'yak-app-disk']);
    expect(await page.locator('body').innerText()).not.toMatch(/runner/i);
});

test('the awake sandboxes card says who holds the slots and who is at their share', async ({ yak, page }) => {
    await yak.open('system/servers-one', (props) => {
        props.awakeSlots.perPersonCap = props.awakeSlots.people[0].awake;
    });

    await expect(page.getByTestId('awake-sandboxes-summary')).toContainText('3 of 10 slots in use, 7 free');
    await expect(page.getByTestId('awake-sandboxes-at-share')).toContainText('Their next sandbox waits');
    await expect(page.getByTestId('awake-sandboxes-cap')).toContainText('Admins only');
});

test('the awake sandboxes card groups the slots by server', async ({ yak, page }) => {
    await yak.open('system/servers', (props) => {
        Object.assign(props.awakeSlots.servers[1], { reviews: 3 });
    });

    await expect(page.getByTestId('awake-server-local')).toContainText('Main server');
    await expect(page.getByTestId('awake-server-local').getByTestId('slot-used')).toHaveCount(3);
    await expect(page.getByTestId('awake-server-runner-1')).toContainText('runner-1 · 3 Yak checks');
    await expect(page.getByTestId('awake-server-runner-1').getByTestId('slot-free')).toHaveCount(13);
    await expect(page.getByTestId('awake-sandboxes-summary')).toHaveText('4 of 24 places in use, 20 free');
});

test('a tab keeps the time window', async ({ yak, page }) => {
    yak.serve('system/server-copying');
    await yak.open('system/servers');
    await page.evaluate(() => window.history.replaceState(window.history.state, '', '?period=24h&filter=x'));

    await page.getByTestId('server-tabs').getByRole('link', { name: /^runner-1\b/ }).click();

    await expect(page).toHaveURL('/system/servers/runner-1?period=24h');
});

test('a full disk is named beside the failed copies in the list', async ({ yak, page }) => {
    await yak.open('system/server-failed', (props) => {
        Object.assign(props.servers[1], { problemCount: 2, problem: '1 template copy failed. The sandbox disk is over 90% full' });
    });

    await expect(card(page)).toContainText('The sandbox disk is over 90% full');
});

test('a member of an install with one server gets no line about adding one and no awake card', async ({ yak, page }) => {
    await yak.open('system/servers-one', (props) => {
        props.auth.user.isAdmin = false;
        props.awakeSlots = null;
    });

    await expect(page.getByTestId('server-card')).toBeVisible();
    await expect(page.getByTestId('awake-sandboxes')).toHaveCount(0);
    await expect(page.getByText('How to add a server')).toHaveCount(0);
});

test('lists all servers, with one chart per measure, and counts the Yak checks of a runner', async ({ yak, page }) => {
    const asked = panels(yak);
    await yak.open('system/servers');

    await expect(page.getByTestId('server-local')).toContainText('3 of 10 sandboxes awake');
    await expect(page.getByTestId('server-runner-1')).toContainText('1 of 14 sandboxes awake, no Yak checks running');
    await expect(page.getByTestId('awake-sandboxes')).toBeVisible();
    await expect.poll(asked).toEqual(['servers-awake', 'servers-cpu', 'servers-disk', 'servers-memory', 'servers-network-in', 'servers-network-out']);
    await expect(page.locator('[data-testid="system-nav"] a[href="/system/servers"]')).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('aside, nav').getByRole('link', { name: 'System' }).first()).toBeVisible();
});

test('names the problem of each server, and shows no value of one that is silent', async ({ yak, page }) => {
    await yak.open('system/servers-trouble');

    await expect(page.getByTestId('server-runner-1')).toContainText('Active, 2 problems');
    await expect(page.getByTestId('server-runner-1')).toContainText('1 template copy failed');
    await expect(page.getByTestId('server-runner-1').locator('.bg-fail')).toHaveCount(1);
    await expect(page.getByTestId('server-runner-2')).toContainText('Not reachable');
    await expect(page.getByTestId('server-runner-2')).toContainText('No answer since 9:03 AM');
    await expect(page.getByTestId('server-runner-2')).toContainText('Unknown');
});

test('opens a server from the tabs by keyboard', async ({ yak, page }) => {
    yak.serve('system/server-copying');
    await yak.open('system/servers');

    const tab = page.getByTestId('server-tabs').getByRole('link', { name: /^runner-1\b/ });
    await tab.focus();
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL('/system/servers/runner-1');
    await expect(page.getByTestId('server-tabs').locator('[aria-current="page"]')).toContainText('runner-1');
});

test('a runner that copies shows how far it is, with its list open', async ({ yak, page }) => {
    const asked = panels(yak);
    await yak.open('system/server-copying');

    await expect(page.getByTestId('server-card')).toContainText('Getting ready');
    await expect(page.getByTestId('templates')).toContainText('2 of 4 are ready on this server.');
    await expect(page.getByTestId('copy-acme/shop')).toContainText(/Copying for 4\d s/);
    await expect(page.getByTestId('copy-acme/website')).toContainText('Waiting');
    await expect.poll(asked).toEqual(['server-cpu runner-1', 'server-disk runner-1', 'server-log runner-1', 'server-memory runner-1', 'server-network runner-1']);

    await page.getByRole('button', { name: 'Hide list' }).click();
    await expect(page.getByTestId('copy-acme/shop')).toHaveCount(0);
});

test('a long list shows what needs attention and the newest, then all', async ({ yak, page }) => {
    await yak.open('system/server-failed', (props) => {
        const ready = props.copies[1];
        props.copies = [props.copies[0], ...Array.from({ length: 23 }, (_, index) => ({ ...ready, id: 100 + index, name: `acme/app-${index}` }))];
    });

    await expect(page.locator('[data-testid^="copy-"]')).toHaveCount(8);
    await page.getByRole('button', { name: 'Show all 24' }).click();
    await expect(page.locator('[data-testid^="copy-"]')).toHaveCount(24);
});

test('Try again sends the request, waits for the job and shows why it could not start', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    const row = page.getByTestId('copy-acme/shop');
    await expect(row).toContainText('Tried 3 times. Yak tries again at 10:20 AM.');

    yak.answer('POST', retryPath, () => {
        const copy = yak.props.copies[0];
        Object.assign(copy, { state: 'pending', error: null, retry: { ...copy.retry, status: 'pending', message: null, finishedAt: null } });
    });
    await row.getByRole('button', { name: 'Try again' }).click();

    await yak.waitForSent('POST', retryPath);
    await expect(row.getByRole('button', { name: 'Starting' })).toBeDisabled();
    await expect(row.getByTestId('pending-action')).toContainText('Waiting for the copy to start');

    Object.assign(yak.props.copies[0], { state: 'failed', error: 'There is not enough disk space on runner-1.', retry: { ...yak.props.copies[0].retry, status: 'failed', message: 'runner-1 did not accept the copy.' } });
    await page.clock.runFor(11_000);

    await expect(row).toContainText('runner-1 did not accept the copy.');
    await expect(row.getByRole('button', { name: 'Try again' })).toBeEnabled();
});

test('a refused try says why at its row until the next try', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    const row = page.getByTestId('copy-acme/shop');
    const sentence = 'runner-1 gives no answer, so Yak cannot copy to it now.';
    let isRefused = true;
    yak.answer('POST', retryPath, () => {
        yak.props.errors = isRefused ? { copy: sentence } : {};
    });

    await row.getByRole('button', { name: 'Try again' }).click();
    await expect(row.getByTestId('retry-answer')).toHaveText(sentence);

    isRefused = false;
    await row.getByRole('button', { name: 'Try again' }).click();
    await expect(row.getByTestId('retry-answer')).toHaveText('');
});

test('a copy that is gone leaves the list, without an error over the page', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    yak.answer('POST', retryPath, () => {
        yak.props.copies.shift();

        return { status: 404, body: '<h1>Not found</h1>', contentType: 'text/html' };
    });

    await page.getByTestId('copy-acme/shop').getByRole('button', { name: 'Try again' }).click();

    await expect(page.getByTestId('copy-acme/shop')).toHaveCount(0);
    await expect(page.locator('dialog, iframe')).toHaveCount(0);
});

test('a runner that is down says since when and what to check', async ({ yak, page }) => {
    await yak.open('system/server-down');

    await expect(card(page)).toContainText('No answer since 9:03 AM. The charts and the log stop there.');
    await expect(card(page).getByRole('link', { name: 'What to check' })).toHaveAttribute('href', /#a-sandbox-server-does-not-work$/);
    await expect(page.getByTestId('templates')).toContainText('4 of 4 were ready on this server.');
});

test('a runner that never answered has no charts and no templates', async ({ yak, page }) => {
    await yak.open('system/server-never');

    await expect(card(page)).toContainText('Yak has never heard from this server.');
    await expect(page.getByTestId('templates')).toHaveCount(0);
    await expect(page.getByTestId('charts')).toHaveCount(0);
});

test('a member sees the counts of the templates and no names', async ({ yak, page }) => {
    await yak.open('system/server-member');

    await expect(page.getByTestId('templates')).toContainText('3 of 4 are ready on this server.');
    await expect(card(page)).toContainText('1 template copy failed');
    await expect(page.getByRole('button', { name: /list|Try again/ })).toHaveCount(0);
    await expect(page.getByText('acme/shop')).toHaveCount(0);
});

test('a repository that became public says why its copy goes', async ({ yak, page }) => {
    await yak.open('system/server-failed', (props) => {
        props.copies = [{ ...props.copies[1], name: 'acme/tools', state: 'deleting', at: null, note: 'This repository is public now, so its old copy must go.' }];
    });

    await expect(page.getByTestId('copy-acme/tools')).toContainText('Deleting');
    await expect(page.getByTestId('copy-acme/tools')).toContainText('its old copy must go');
});

test('works without telemetry', async ({ yak, page }) => {
    await yak.open('system/servers', (props) => {
        props.telemetryEnabled = false;
    });

    await expect(page.getByTestId('server-runner-1')).toBeVisible();
    await expect(card(page)).toContainText('Telemetry is off, so Yak keeps no charts.');
    await expect(page.getByTestId('charts')).toHaveCount(0);
    expect(yak.sentTo('GET', /\/telemetry-ui\//)).toEqual([]);
});

test('shows the values when telemetry answers its start with an error', async ({ yak, page }) => {
    yak.answer('GET', bootstrapPath, { status: 500, json: { message: 'Broken' } });
    await yak.open('system/server-failed');

    await showsValues(page);
    await page.clock.runFor(30_000);
    await expect(page.locator('.t-scope')).toContainText(/Broken|wrong|500/i);
    await showsValues(page);
});

test('shows the values while telemetry does not answer, and the menu and toolbar come later', async ({ yak, page }) => {
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    yak.answer('GET', bootstrapPath, async () => {
        await held;
    });
    await yak.open('system/server-failed');

    await showsValues(page);
    await expect(page.getByTestId('charts')).toHaveCount(0);
    await expect(page.getByTestId('system-nav').getByRole('link', { name: 'Dashboard' })).toHaveCount(0);
    release();
});

test('a tab keeps the focus and telemetry is not asked again', async ({ yak, page }) => {
    yak.serve('system/server-copying');
    await yak.open('system/servers');
    await expect(page.getByTestId('system-nav').getByRole('link', { name: 'Dashboard' })).toBeVisible();

    const tab = page.getByTestId('server-tabs').getByRole('link', { name: /^runner-1\b/ });
    await tab.focus();
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('templates')).toBeVisible();
    await expect(tab).toBeFocused();
    await expect(page.getByTestId('charts')).toBeVisible();
    expect(yak.sentTo('GET', bootstrapPath)).toHaveLength(1);
});

test('the focus stays on the row through Try again, also when the row moves', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    const row = page.getByTestId('copy-acme/shop');
    yak.answer('POST', retryPath, () => {
        const [failed, ...others] = yak.props.copies;
        yak.props.copies = [...others, { ...failed, state: 'pending', error: null, retry: { ...failed.retry, status: 'pending', message: null } }];
    });

    await row.getByRole('button', { name: 'Try again: acme/shop' }).focus();
    await page.keyboard.press('Enter');

    await expect(row.getByTestId('pending-action')).toBeVisible();
    await expect(row).toBeFocused();
});

test('a copy that waits, then runs, then fails says only what it does', async ({ yak, page }) => {
    await yak.open('system/server-failed', (props) => {
        Object.assign(props.copies[0], { state: 'pending', error: null, retry: { ...props.copies[0].retry, status: 'pending', message: null } });
    });
    const row = page.getByTestId('copy-acme/shop');
    await expect(row.getByTestId('pending-action')).toContainText('Waiting for the copy to start');

    Object.assign(yak.props.copies[0], { state: 'copying', at: yak.props.copies[1].at });
    await page.clock.runFor(11_000);
    await expect(row).toContainText('Copying for');
    await expect(row.getByTestId('pending-action')).toHaveCount(0);
    await expect(row.getByRole('button')).toHaveCount(0);

    Object.assign(yak.props.copies[0], { state: 'failed', error: 'The disk is full.', retry: { ...yak.props.copies[0].retry, status: 'failed', message: 'The disk is full.' } });
    await page.clock.runFor(11_000);
    await expect(row).toContainText('The disk is full.');
    await expect(row.getByRole('button', { name: 'Try again: acme/shop' })).toBeEnabled();
});

test('a double click on Try again sends one request', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    yak.answer('POST', retryPath, async () => new Promise<void>(() => {}));

    await page.getByTestId('copy-acme/shop').getByRole('button', { name: 'Try again: acme/shop' }).dblclick();

    await yak.waitForSent('POST', retryPath);
    await expect(page.getByRole('button', { name: 'Starting: acme/shop' })).toBeDisabled();
    expect(yak.sentTo('POST', retryPath)).toHaveLength(1);
});

test('a server that left the configuration leads back to the list, without an error over the page', async ({ yak, page }) => {
    yak.serve('system/servers');
    await yak.open('system/server-failed');
    yak.answer('GET', '/system/servers/runner-1', { status: 404, body: '<h1>Not found</h1>', contentType: 'text/html' });

    await page.clock.runFor(11_000);

    await expect(page).toHaveURL(/\/system\/servers(\?.*)?$/);
    await expect(page.getByTestId('server-local')).toBeVisible();
    await expect(page.locator('dialog, iframe')).toHaveCount(0);
});

test('a poll that fails keeps the values and says so in one line until one works', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    let isBroken = true;
    yak.answer('GET', '/system/servers/runner-1', () => (isBroken ? { status: 500, body: '<h1>Error</h1>', contentType: 'text/html' } : undefined));

    await page.clock.runFor(21_000);

    await expect(card(page).getByRole('status').filter({ hasText: staleLine })).toHaveCount(1);
    await showsValues(page);
    await expect(page.locator('dialog, iframe')).toHaveCount(0);
    await expect(page.getByText('Something went wrong')).toHaveCount(0);

    isBroken = false;
    await page.clock.runFor(11_000);
    await expect(page.getByText(staleLine)).toHaveCount(0);
});

test('a server that answers without a reading shows Unknown', async ({ yak, page }) => {
    await yak.open('system/servers', (props) => {
        Object.assign(props.servers[1], { memory: null, cpu: null, disk: null });
    });

    await expect(page.getByTestId('server-runner-1')).toContainText('Active');
    await expect(page.getByTestId('server-runner-1').getByText('Unknown')).toHaveCount(3);
});

test('a runner without templates says so in one sentence', async ({ yak, page }) => {
    await yak.open('system/servers', (props) => {
        Object.assign(props.servers[1], { state: 'preparing', templates: { ready: 0, total: 0 } });
    });

    await expect(page.getByTestId('server-runner-1')).toContainText('There are no templates yet.');
    await expect(page.getByTestId('server-runner-1')).not.toContainText('0 of 0');
});

for (const [saved, text] of [['system/server-copying', 'Getting ready'], ['system/server-failed', 'Active, 1 problem'], ['system/server-down', 'No answer since'], ['system/server-never', 'No contact yet']] as const) {
    test(`${saved} shows its state with telemetry off`, async ({ yak, page }) => {
        await yak.open(saved, (props) => {
            props.telemetryEnabled = false;
        });

        await expect(card(page)).toContainText(text);
        await expect(page.getByTestId('charts')).toHaveCount(0);
        expect(yak.sentTo('GET', /\/telemetry-ui\//)).toEqual([]);
    });
}

test('a long list of waiting copies is capped', async ({ yak, page }) => {
    await yak.open('system/server-copying', (props) => {
        const waiting = props.copies.find((copy: { state: string }) => copy.state === 'pending');
        props.copies.push(...Array.from({ length: 20 }, (_, index) => ({ ...waiting, id: 100 + index, name: `acme/app-${index}` })));
    });

    await expect(page.locator('[data-testid^="copy-"]')).toHaveCount(8);
    await expect(page.getByTestId('more-waiting')).toContainText('16 more');
});

const settingsPath = /\/system\/servers\/runner-1\/settings$/;
const drainPath = /\/system\/servers\/runner-1\/drain$/;

test('an admin saves what runs on a server', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    const settings = page.getByTestId('server-settings');
    const save = settings.getByRole('button', { name: 'Save' });
    await expect(save).toBeDisabled();
    await expect(settings).toContainText('Empty means 10, as on the main server.');

    await settings.getByRole('switch', { name: 'Threads' }).click();
    await settings.getByRole('textbox', { name: 'Awake sandboxes' }).fill('14 x');
    yak.answer('PUT', settingsPath, () => {
        Object.assign(yak.props.controls.settings, { acceptsThreads: true, awakeLimit: 14 });
    });
    await save.click();

    expect((await yak.waitForSent('PUT', settingsPath)).body).toEqual({ accepts_threads: true, awake_cap: 14, review_cap: null });
    await expect(settings.getByRole('status')).toHaveText('Saved');
    await expect(save).toBeDisabled();
    await expect(settings.getByRole('textbox', { name: 'Awake sandboxes' })).toHaveValue('14');

    await settings.getByRole('textbox', { name: 'Yak checks' }).fill('6');
    await expect(settings.getByRole('status')).toHaveText('');
    await expect(save).toBeEnabled();
});

test('a refused limit says why at its field and keeps what was typed', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    const settings = page.getByTestId('server-settings');
    yak.answer('PUT', settingsPath, () => {
        yak.props.errors = { awake_cap: 'Choose a number from 1 to 100, or leave it empty.' };
    });

    const limit = settings.getByRole('textbox', { name: 'Awake sandboxes' });
    await limit.fill('400');
    await settings.getByRole('button', { name: 'Save' }).click();

    await expect(settings.getByRole('alert')).toHaveText('Choose a number from 1 to 100, or leave it empty.');
    await expect(limit).toHaveValue('400');
    await expect(limit).toHaveAttribute('aria-invalid', 'true');
});

test('a setting that somebody else saves shows, and keeps what is typed here', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    const settings = page.getByTestId('server-settings');
    await settings.getByRole('textbox', { name: 'Yak checks' }).fill('6');

    Object.assign(yak.props.controls.settings, { acceptsThreads: true });
    await page.clock.runFor(11_000);

    await expect(settings.getByRole('switch', { name: 'Threads' })).toBeChecked();
    await expect(settings.getByRole('textbox', { name: 'Yak checks' })).toHaveValue('6');
});

test('Drain asks first, then shows what is left', async ({ yak, page }) => {
    await yak.open('system/server-failed', (props) => {
        props.controls.sandboxes = 5;
    });
    await page.getByTestId('drain').getByRole('button', { name: 'Drain' }).click();
    const dialog = page.getByRole('alertdialog', { name: 'Drain runner-1?' });
    await expect(dialog).toContainText('Yak pushes the work of 5 sandboxes and deletes them.');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    expect(yak.sentTo('POST', drainPath)).toHaveLength(0);

    yak.answer('POST', drainPath, () => {
        yak.props.servers[1].state = 'draining';
        yak.props.controls = { sandboxes: 5, settings: null, drain: { working: 2, reviews: 1, idle: 3, held: [] } };
    });
    await page.getByTestId('drain').getByRole('button', { name: 'Drain' }).click();
    await dialog.getByRole('button', { name: 'Drain' }).click();

    await expect(page.getByTestId('server-card')).toContainText('Draining');
    await expect(page.getByTestId('drain').getByRole('listitem')).toHaveText(['2 turns still run', '1 Yak check still runs', 'Yak saves and deletes 3 idle sandboxes']);
    await expect(page.getByTestId('server-settings')).toHaveCount(0);
    expect(yak.sentTo('POST', drainPath)).toHaveLength(1);
});

test('a drain that did not start says so, and Retry starts it', async ({ yak, page }) => {
    await yak.open('system/server-failed');
    let isBroken = true;
    yak.answer('POST', drainPath, () => {
        if (isBroken) {
            return { status: 500, body: '<h1>Error</h1>', contentType: 'text/html' };
        }
        yak.props.controls = { sandboxes: 0, settings: null, drain: { working: 0, reviews: 0, idle: 0, held: [] } };

        return undefined;
    });
    await page.getByTestId('drain').getByRole('button', { name: 'Drain' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Drain' }).click();

    await expect(page.getByTestId('job-failure')).toContainText('The drain did not start');
    await expect(page.locator('dialog, iframe')).toHaveCount(0);

    isBroken = false;
    await page.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('drain')).toContainText('No sandboxes are left');
    await expect(page.getByTestId('job-failure')).toHaveCount(0);
});

test('a server that drains names the threads that stay, one in a repository of others without a link, and can be used again', async ({ yak, page }) => {
    await yak.open('system/server-draining', (props) => {
        Object.assign(props.controls.drain.held[0], { title: 'A thread of Priya Shah', url: null });
    });
    const drain = page.getByTestId('drain');

    await expect(drain).toContainText('2 threads keep the server from being empty');
    await expect(drain.getByRole('link', { name: 'Fix the invoice export' })).toHaveAttribute('href', /\/threads\//);
    await expect(drain).toContainText('Yak could not push its work: the branch is protected. Yak tries again every hour.');
    await expect(drain).toContainText('A thread of Priya Shah');
    await expect(drain).toContainText('Priya can publish it, or delete the thread.');
    await expect(drain.getByRole('link')).toHaveCount(1);

    yak.answer('DELETE', drainPath, () => {
        yak.props.servers[1].state = 'active';
        yak.props.controls = { sandboxes: 5, settings: { acceptsThreads: true, awakeLimit: null, reviewLimit: null, defaultAwakeLimit: 10 }, drain: null };
    });
    await drain.getByRole('button', { name: 'Use again' }).click();

    await expect(page.getByTestId('server-settings')).toBeVisible();
    await expect(page.getByTestId('server-card')).toContainText('Active');
});

test('a drain waits for a server that does not answer', async ({ yak, page }) => {
    await yak.open('system/server-draining', (props) => {
        props.servers[1].state = 'unreachable';
    });

    await expect(page.getByTestId('drain')).toContainText('Yak continues when the server answers again.');
});

test('the drain goes on by itself on an open page until the server is empty', async ({ yak, page }) => {
    await yak.open('system/server-draining');

    yak.props.servers[1].state = 'empty';
    yak.props.controls = { sandboxes: 0, settings: null, drain: { working: 0, reviews: 0, idle: 0, held: [] } };
    await page.clock.runFor(11_000);

    await expect(page.getByTestId('server-card')).toContainText('Empty');
    await expect(page.getByTestId('drain')).toContainText('You can restart or remove this server now.');
});

test('a member sees that a server drains, without controls', async ({ yak, page }) => {
    await yak.open('system/server-draining', (props) => {
        props.controls = null;
        props.copies = null;
        props.auth.user.isAdmin = false;
    });

    await expect(page.getByTestId('server-card')).toContainText('Draining');
    await expect(page.getByTestId('drain')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /Drain|Use again|Save/ })).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the controls fit', async ({ yak, page }) => {
        for (const saved of ['system/server-failed', 'system/server-draining']) {
            await yak.open(saved);
            await expect(page.getByTestId('drain')).toBeVisible();
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
        }
    });

    test('brings the tab of the open server into view without moving the page sideways', async ({ yak, page }) => {
        await yak.open('system/server-failed', (props) => {
            const last = props.servers[2];
            props.servers.push(...[3, 4].map((number) => ({ ...last, name: `runner-${number}`, label: `runner-${number}` })));
            props.selected = 'runner-4';
            props.copies = null;
            props.controls = null;
        });

        // The tab is inside the bar sideways, and nothing has scrolled up or down: the menu above the page stays.
        await expect.poll(() => page.getByTestId('server-tabs').evaluate((bar) => {
            const tab = bar.querySelector('[aria-current="page"]')!.getBoundingClientRect();
            const edges = bar.getBoundingClientRect();

            return tab.left >= edges.left - 1 && tab.right <= edges.right + 1;
        })).toBe(true);
        expect(await page.evaluate(() => [...document.querySelectorAll('*')].filter((element) => element.scrollTop > 0).length)).toBe(0);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    });
});

test('thread routing shows the spread, and on a click why a thread went to its server', async ({ yak, page }) => {
    await yak.open('system/servers-routing', (props) => {
        Object.assign(props.routing.threads[1], { title: null, repo: null, url: null });
        props.routing.moreWaiting = 2;
    });
    const routing = page.getByTestId('thread-routing');
    const rows = routing.getByTestId('routed-thread');

    await expect(routing.getByTestId('routing-share')).toContainText('2 threads, 67%');
    await expect(rows.first()).toContainText('No server yet');
    await expect(rows.nth(1)).toContainText('A thread in a repository you cannot open');
    await expect(routing).toContainText('2 more threads wait for a server.');

    const last = rows.last().getByRole('button');
    await last.press('Enter');
    await expect(last).toHaveAttribute('aria-expanded', 'true');
    await expect(rows.last()).toContainText('The main server was the only server that could take it.');
    await expect(rows.last().getByRole('row', { name: /^runner-1/ })).toHaveText(/Unknown.*No answer/);
    await expect(rows.last().getByRole('link', { name: 'Open thread' })).toBeVisible();

    // A sub-thread follows its parent, so there is nothing to compare.
    await rows.nth(2).getByRole('button').click();
    await expect(rows.nth(2)).toContainText('was the server for the parent thread');
    await expect(rows.nth(2).getByRole('table')).toHaveCount(0);
});

test('thread routing is empty before the first thread, and absent with one server', async ({ yak, page }) => {
    await yak.open('system/servers');
    await expect(page.getByTestId('thread-routing')).toContainText('The next one shows here.');

    await yak.open('system/servers-one');
    await expect(page.getByTestId('server-card')).toBeVisible();
    await expect(page.getByTestId('thread-routing')).toHaveCount(0);
});

test('a page that the browser kept from before the deploy opens without thread routing', async ({ yak, page }) => {
    await yak.open('system/servers', (props) => {
        delete props.routing;
    });

    await expect(page.getByTestId('server-runner-1')).toBeVisible();
    await expect(page.getByTestId('thread-routing')).toHaveCount(0);
});

test('thread routing takes in a new thread while the page is open', async ({ yak, page }) => {
    await yak.open('system/servers-routing');
    await expect(page.getByTestId('routed-thread').first()).toContainText('Translate the checkout');

    yak.props.routing.threads.unshift({ ...yak.props.routing.threads[1], key: 'placed-999', title: 'Just came in' });
    await page.clock.runFor(11_000);

    await expect(page.getByTestId('routed-thread').first()).toContainText('Just came in');
});
