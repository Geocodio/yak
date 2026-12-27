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

test('one server shows its values, charts and log, without tabs, list or the word runner', async ({ yak, page }) => {
    const asked = panels(yak);
    await yak.open('system/servers-one');

    await expect(page.getByRole('heading', { level: 1, name: 'Server' })).toBeVisible();
    await expect(page.getByTestId('server-card')).toContainText('3 of 10 sandboxes awake');
    await expect(page.getByTestId('server-tabs')).toHaveCount(0);
    await expect(page.getByTestId('server-local')).toHaveCount(0);
    await expect(page.getByTestId('awake-sandboxes')).toBeVisible();
    await expect(card(page).getByRole('link', { name: 'How to add a server' })).toHaveAttribute('href', /#add-a-sandbox-server$/);
    await expect.poll(asked).toEqual(['main-server-log', 'server-cpu local', 'server-disk local', 'server-memory local', 'server-network local', 'system-filesystem Yak', 'system-memory Yak', 'yak-app-disk']);
    expect(await page.locator('body').innerText()).not.toMatch(/runner/i);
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

test('lists all servers, with one chart per measure, and claims no sandbox on a runner', async ({ yak, page }) => {
    const asked = panels(yak);
    await yak.open('system/servers');

    await expect(page.getByTestId('server-local')).toContainText('3 of 10 sandboxes awake');
    await expect(page.getByTestId('server-runner-1')).toContainText('Yak does not place sandboxes here yet.');
    await expect(page.getByTestId('server-runner-1')).not.toContainText('awake');
    await expect(page.getByTestId('awake-sandboxes')).toBeVisible();
    await expect.poll(asked).toEqual(['servers-awake', 'servers-cpu', 'servers-disk', 'servers-memory', 'servers-network-in', 'servers-network-out']);
    await expect(page.locator('[data-testid="system-nav"] a[href="/system/servers"]')).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('aside, nav').getByRole('link', { name: 'System' }).first()).toBeVisible();
});

test('names the problem of each server, and shows no value of one that is silent', async ({ yak, page }) => {
    await yak.open('system/servers-trouble');

    await expect(page.getByTestId('server-runner-1')).toContainText('Active, 1 problem');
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
    await expect(row.getByRole('alert')).toHaveText(sentence);

    isRefused = false;
    await row.getByRole('button', { name: 'Try again' }).click();
    await expect(row.getByRole('alert')).toHaveCount(0);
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

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('brings the tab of the open server into view without moving the page sideways', async ({ yak, page }) => {
        await yak.open('system/server-failed', (props) => {
            const last = props.servers[2];
            props.servers.push(...[3, 4].map((number) => ({ ...last, name: `runner-${number}`, label: `runner-${number}` })));
            props.selected = 'runner-4';
            props.copies = null;
        });

        await expect(page.getByTestId('server-tabs').locator('[aria-current="page"]')).toBeInViewport();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    });
});
