import { expect, test } from '../support/yak.ts';

const fakeBridge = () => {
    const calls: string[] = [];
    let announce: (version: string) => void = () => {};
    (window as unknown as { __calls: string[]; __announce: (version: string) => void }).__calls = calls;
    (window as unknown as { __announce: (version: string) => void }).__announce = (version) => announce(version);
    (window as unknown as { yakDesktop: unknown }).yakDesktop = {
        version: '0.1.0',
        setTabStatus: (status: string) => calls.push(`status:${status}`),
        restartToUpdate: () => calls.push('restart'),
        onUpdateReady: (callback: (version: string) => void) => {
            announce = callback;

            return () => {};
        },
    };
};

test('a thread that waits for the person puts the dot on the Mac app tab', async ({ yak, page }) => {
    await page.addInitScript(fakeBridge);
    await yak.open('thread/working', (props) => {
        props.request.status = { key: 'needs_you', label: 'Needs you', tone: 'warn' };
        // The dot follows the state the sidebar's thread list shows for the thread.
        const row = props.threadList?.threads.find((thread) => thread.id === props.thread.id);
        if (row) {
            row.viewerState = 'needs_you';
        }
    });

    await expect.poll(() => page.evaluate(() => (window as unknown as { __calls: string[] }).__calls)).toContain('status:needsYou');
});

test('the sidebar offers to restart once an update is ready, and restarts on click', async ({ yak, page }) => {
    await page.addInitScript(fakeBridge);
    await yak.open('thread/working');
    await expect(page.getByTestId('restart-to-update')).toHaveCount(0);

    await page.evaluate(() => (window as unknown as { __announce: (version: string) => void }).__announce('0.2.0'));
    await expect(page.getByTestId('restart-to-update')).toBeVisible();
    await expect(page.getByTestId('restart-to-update')).toHaveText('Restart to update');
    await page.getByTestId('restart-to-update').click();

    expect(await page.evaluate(() => (window as unknown as { __calls: string[] }).__calls)).toContain('restart');
});

test('without the bridge there is no restart line', async ({ yak, page }) => {
    await yak.open('thread/working');

    await expect(page.getByTestId('sidebar')).toBeVisible();
    await expect(page.getByTestId('restart-to-update')).toHaveCount(0);
});

test.describe('in the Mac app window', () => {
    test.use({ userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) YakDesktop/0.1.0' });

    test('an open thread joins its presence channel, so no notification arrives while it is open', async ({ yak, page }) => {
        await page.addInitScript(fakeBridge);
        await yak.open('thread/live/team');

        await expect(page.getByTestId('thread-header')).toBeVisible();
        await expect.poll(() => yak.live.hasSubscriber('presence-thread-presence.thread01')).toBe(true);
    });
});

test('a changed fragment on an open thread scrolls to the card, also when it is set again', async ({ yak, page }) => {
    await yak.open('thread/embed/conversation');
    await expect(page.locator('#card-question')).toBeVisible();
    await page.evaluate(() => window.scrollTo(0, 0));

    await page.evaluate(() => (window.location.hash = 'card-question'));
    await expect(page.locator('#card-question')).toHaveAttribute('data-fragment-target', /.*/);
    await expect(page.locator('#card-question')).toBeInViewport();

    await page.evaluate(() => {
        document.getElementById('card-question')?.scrollIntoView({ block: 'start' });
        window.scrollBy(0, 600);
        window.dispatchEvent(new HashChangeEvent('hashchange'));
    });
    await expect(page.locator('#card-question')).toBeInViewport();
});
