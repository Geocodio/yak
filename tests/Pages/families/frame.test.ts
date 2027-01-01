import { expect, savedPage, test } from '../support/yak.ts';

for (const [width, isBeside] of [[2560, true], [1440, false]] as const) {
test(`shows the output ${isBeside ? 'beside the conversation' : 'instead of the conversation'} at ${width} px`, async ({ yak, page }) => {
    await page.setViewportSize({ width, height: 900 });
    yak.answer('GET', /\/files\/.+/, { body: '<h1>A shared page</h1>', contentType: 'text/html' });
    yak.serve('thread/families/sub-thread', (props) => {
        props.sharedFiles = savedPage('thread/families/variants').props.sharedFiles.slice(0, 1);
    });
    await yak.open('thread/families/pull-requests', undefined, '/threads/thread01#panel=thread:cd000001');
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');

    await frame.getByTestId('shared-file-open').click();

    await expect(frame.getByTestId('thread-dock')).toBeVisible();
    await expect(frame.getByTestId('thread-composer-input')).toBeVisible({ visible: isBeside });
});
}

test('keeps the frame layout after an action that answers with the address of the thread', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.serve('thread/families/co-owner-failed-sub-thread', (props) => {
        props.card = 'stopped';
        props.stopped = { kind: 'yak_stopped', summary: 'CI failed twice on the same test.', detail: null, nextStep: 'Retry it.', isWaitingForSetup: false, isSandboxOutOfMemory: false, isRestartedForUpdate: false, stoppedAt: null };
    });
    yak.answer('POST', '/threads/dcs00001/retry', { status: 303, headers: { location: '/threads/dcs00001' } });
    await yak.open('thread/families/pull-requests', undefined, '/threads/thread01#panel=thread:dcs00001');
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');

    await frame.getByTestId('stop-retry').click();

    await yak.waitForSent('POST', '/threads/dcs00001/retry', 1);
    await expect(frame.getByTestId('thread-composer-input')).toBeVisible();
    await expect(frame.getByTestId('app-shell')).toHaveCount(0);
});

test('keeps the output closed in the address when a reload that started while it was open ends after Back', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.answer('GET', /\/files\/.+/, { body: '<h1>A shared page</h1>', contentType: 'text/html' });
    yak.serve('thread/families/sub-thread', (props) => {
        props.sharedFiles = savedPage('thread/families/variants').props.sharedFiles.slice(0, 1);
    });
    await yak.open('thread/families/pull-requests', undefined, '/threads/thread01#panel=thread:cd000001');
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');
    await frame.getByTestId('shared-file-open').click();
    await expect(frame.getByTestId('thread-dock')).toBeVisible();

    // The page reads its props again with the output open in the address, and the answer waits until after Back.
    let release = () => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', '/threads/cd000001', async (sent) => {
        if (sent.query.panel !== undefined) {
            await held;
        }
    });
    const reloads = yak.sentTo('GET', '/threads/cd000001').length;
    await expect.poll(() => yak.live.hasSubscriber('private-thread.cd000001')).toBe(true);
    const { latestSequence } = savedPage('thread/families/sub-thread').answers!['/threads/cd000001/events'] as { latestSequence: number };
    yak.live.send('private-thread.cd000001', 'thread.event', { sequence: latestSequence + 1, type: 'thread', data: { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'changed' }, createdAt: '2026-03-02T09:31:00+00:00' });
    await expect(async () => {
        await page.clock.runFor(500);
        expect(yak.sentTo('GET', '/threads/cd000001').length).toBeGreaterThan(reloads);
    }).toPass();
    await frame.getByTestId('panel-frame-back').click();
    await expect(frame.getByTestId('thread-composer-input')).toBeVisible();
    release();
    await expect.poll(() => frame.locator('body').evaluate(() => window.location.hash)).toBe('');

    // A link to the output on this page opens it again.
    await frame.locator('body').evaluate(() => {
        const link = document.createElement('a');
        link.href = '#panel=preview';
        document.body.append(link);
        link.click();
    });
    await expect(frame.getByTestId('thread-dock')).toBeVisible();
});

test('Cmd+Shift+O in the composer of a sub-thread panel opens the new thread dialog of the page', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.serve('thread/families/sub-thread');
    await yak.open('thread/families/pull-requests', (props) => {
        const { repos, picker, defaultRepo, defaultVisibility } = savedPage('home/start').props;
        props.newThread = { repos, picker, defaultRepo, defaultVisibility, lastPicks: null };
    }, '/threads/thread01#panel=thread:cd000001');

    await page.frameLocator('[data-testid="sub-thread-frame"]').getByTestId('thread-composer-input').click();
    await page.keyboard.press('Meta+Shift+o');

    await expect(page.getByTestId('new-thread-dialog')).toBeVisible();
});

for (const hasAsk of [true, false]) {
    test(`Cmd+J in a sub-thread panel ${hasAsk ? 'opens the conversation of the page' : 'stays with the browser on a page without Ask Yak'}`, async ({ yak, page }) => {
        const turnOn = (props: { hasAsk?: true }): void => {
            if (!hasAsk) {
                delete props.hasAsk;
            }
        };
        await page.setViewportSize({ width: 1440, height: 900 });
        yak.serve('thread/families/sub-thread', turnOn);
        await yak.open('thread/families/pull-requests', turnOn, '/threads/thread01#panel=thread:cd000001');
        const composer = page.frameLocator('[data-testid="sub-thread-frame"]').getByTestId('thread-composer-input');
        await composer.click();

        const isTaken = await composer.evaluate((field) => !field.dispatchEvent(new KeyboardEvent('keydown', { key: 'j', metaKey: true, bubbles: true, cancelable: true })));

        expect(isTaken).toBe(hasAsk);
        await expect(page.getByTestId('ask-conversation')).toHaveCount(hasAsk ? 1 : 0);
    });
}
