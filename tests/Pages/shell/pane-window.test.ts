import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

/** The app on an iPad or a headset. In the window of a pane it also gives the page the name of that pane. */
async function insideApp(page: Page, pane: string | null = null): Promise<() => Promise<unknown[]>> {
    await page.addInitScript((name) => {
        const sent: unknown[] = [];
        Object.assign(window, { yakAppOpensPanes: true, sentToApp: sent, webkit: { messageHandlers: { yakApp: { postMessage: (message: unknown) => sent.push(message) } } } });
        if (name !== null) {
            window.name = `yak-pane:${name}`;
        }
    }, pane);

    return () => page.evaluate(() => (window as unknown as { sentToApp: unknown[] }).sentToApp);
}

const thread = 'thread/changes/diff';

test.describe('a pane in a window of its own', () => {
    test.use({ viewport: { width: 1180, height: 820 } });

    test('opens from its button, and leaves the main window', async ({ yak, page }) => {
        const sentToApp = await insideApp(page);
        const { props } = await yak.open(thread);
        const toggle = page.getByTestId('thread-dock-toggle-files');
        await toggle.click();
        await expect(page.getByTestId('files-view')).toBeVisible();
        await toggle.click({ button: 'right' });
        await page.getByRole('menuitem', { name: 'Open Files in its own window' }).click();
        expect(await sentToApp()).toEqual([{ type: 'openPane', threadId: props.thread.id, pane: 'files' }]);
        await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    });

    test('opens from the menu of the thread without a pointer', async ({ yak, page }) => {
        const sentToApp = await insideApp(page);
        const { props } = await yak.open(thread);
        await page.getByTestId('thread-menu').press('Enter');
        await page.getByTestId('thread-menu-pane-window').press('ArrowRight');
        await page.getByTestId('thread-menu-pane-window-overview').press('Enter');
        expect(await sentToApp()).toEqual([{ type: 'openPane', threadId: props.thread.id, pane: 'overview' }]);
    });

    test('is not offered in a browser', async ({ yak, page }) => {
        await yak.open(thread);
        await page.getByTestId('thread-dock-toggle-files').click({ button: 'right' });
        await expect(page.getByRole('menu')).toHaveCount(0);
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-copy-link')).toBeVisible();
        await expect(page.getByTestId('thread-menu-pane-window')).toHaveCount(0);
    });

    test('is not offered in an app that has one window', async ({ yak, page }) => {
        await page.addInitScript(() => Object.assign(window, { webkit: { messageHandlers: { yakApp: { postMessage: () => undefined } } } }));
        await yak.open(thread);
        await page.getByTestId('thread-dock-toggle-files').click({ button: 'right' });
        await expect(page.getByRole('menu')).toHaveCount(0);
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-copy-link')).toBeVisible();
        await expect(page.getByTestId('thread-menu-pane-window')).toHaveCount(0);
    });

    test('shows the pane alone and sends everything else to the main window', async ({ yak, page }) => {
        const sentToApp = await insideApp(page, 'files');
        const { props } = await yak.open(thread, undefined, '/threads/thread01#panel=files');
        await expect(page.getByTestId('files-view')).toBeVisible();
        await expect(page.getByTestId('pane-window-header')).toContainText(props.thread.title);
        for (const part of ['thread-header', 'thread-conversation', 'thread-dock-hide-thread', 'thread-dock-show-thread', 'thread-phone-tabs']) {
            await expect(page.getByTestId(part)).toBeHidden();
        }
        await page.getByTestId('pane-window-open-thread').click();
        expect(await sentToApp()).toEqual([{ type: 'openInMain', path: `/threads/${props.thread.id}` }]);
        await page.evaluate(() => {
            const link = Object.assign(document.createElement('a'), { href: '/threads/thread02#message-3', textContent: 'Elsewhere' });
            document.body.append(link);
            link.click();
        });
        expect((await sentToApp()).at(-1)).toEqual({ type: 'openInMain', path: '/threads/thread02#message-3' });
        expect(new URL(page.url()).pathname).toBe('/threads/thread01');
    });

    test('sends a button that goes to another thread to the main window', async ({ yak, page }) => {
        const sentToApp = await insideApp(page, 'overview');
        await yak.open(thread, undefined, '/threads/thread01#panel=overview');
        await page.getByTestId('pane-window-overview').getByRole('button', { name: 'Scout the API' }).click();
        await expect.poll(sentToApp).toEqual([{ type: 'openInMain', path: expect.stringMatching(/^\/threads\/\w+$/) }]);
        expect(new URL(page.url()).pathname).toBe('/threads/thread01');
    });

    test('keeps no notification back and does not mark the thread as read', async ({ yak, page }) => {
        await insideApp(page, 'files');
        await yak.open(thread, undefined, '/threads/thread01#panel=files');
        await expect.poll(() => yak.sentTo('POST', '/broadcasting/auth').length).toBeGreaterThan(0);
        const channels = yak.sentTo('POST', '/broadcasting/auth').map(({ body }) => String(body.channel_name));
        expect(channels.filter((channel) => channel.includes('thread-viewing'))).toEqual([]);
        expect(yak.sentTo('POST', /\/seen$/)).toEqual([]);
    });

    test('shows the overview, and comes back to it from a view', async ({ yak, page }) => {
        await insideApp(page, 'overview');
        await yak.open(thread, undefined, '/threads/thread01#panel=overview');
        await expect(page.getByTestId('pane-window-overview')).toBeVisible();
        await expect(page.getByTestId('pane-window-empty')).toHaveCount(0);
        await page.evaluate(() => { window.location.hash = '#panel=files'; });
        await expect(page.getByTestId('files-view')).toBeVisible();
        await page.getByTestId('pane-window-back').click();
        await expect(page.getByTestId('pane-window-overview')).toBeVisible();
    });

    test('says so when the thread has no such pane, or is gone', async ({ yak, page }) => {
        const sentToApp = await insideApp(page, 'terminal');
        await yak.open(thread, (props) => { props.thread.status = 'closed'; }, '/threads/thread01#panel=terminal');
        await expect(page.getByTestId('pane-window-empty')).toContainText('This thread has no terminal');
        await page.getByRole('button', { name: 'Close window' }).click();
        expect(await sentToApp()).toEqual([{ type: 'closeWindow' }]);

        // The server answers a deleted thread with the home page.
        await yak.open('observations/index');
        await expect(page.getByTestId('pane-window-gone')).toBeVisible();
    });

    test('names the view that is missing, not the pane of the window', async ({ yak, page }) => {
        await insideApp(page, 'overview');
        await yak.open(thread, (props) => { props.thread.status = 'closed'; }, '/threads/thread01#panel=terminal');
        await expect(page.getByTestId('pane-window-empty')).toContainText('This thread has no terminal');
        await expect(page.getByTestId('pane-window-overview')).toHaveCount(0);
        await page.getByTestId('pane-window-back').click();
        await expect(page.getByTestId('pane-window-overview')).toBeVisible();
        await expect(page.getByTestId('pane-window-empty')).toHaveCount(0);
    });

    test('says that it is offline and keeps what was loaded', async ({ yak, page }) => {
        await insideApp(page, 'files');
        await yak.open(thread, undefined, '/threads/thread01#panel=files');
        await expect(page.getByTestId('files-view')).toBeVisible();
        await page.context().setOffline(true);
        await expect(page.getByTestId('pane-window-offline')).toBeVisible();
        await expect(page.getByTestId('files-view')).toBeVisible();
    });
});

test('a narrow pane window shows the pane too', async ({ yak, page }) => {
    await page.setViewportSize({ width: 600, height: 800 });
    await insideApp(page, 'files');
    await yak.open(thread, undefined, '/threads/thread01#panel=files');
    await expect(page.getByTestId('files-view')).toBeVisible();
    await expect(page.getByTestId('thread-phone-tabs')).toHaveCount(0);
});
