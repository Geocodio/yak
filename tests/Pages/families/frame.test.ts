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
        props.stopped = { kind: 'yak_stopped', summary: 'CI failed twice on the same test.', detail: null, nextStep: 'Retry it.', isWaitingForSetup: false, isSandboxOutOfMemory: false };
    });
    yak.answer('POST', '/threads/dcs00001/retry', { status: 303, headers: { location: '/threads/dcs00001' } });
    await yak.open('thread/families/pull-requests', undefined, '/threads/thread01#panel=thread:dcs00001');
    const frame = page.frameLocator('[data-testid="sub-thread-frame"]');

    await frame.getByTestId('stop-retry').click();

    await yak.waitForSent('POST', '/threads/dcs00001/retry', 1);
    await expect(frame.getByTestId('thread-composer-input')).toBeVisible();
    await expect(frame.getByTestId('app-shell')).toHaveCount(0);
});
