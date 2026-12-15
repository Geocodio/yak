import { expect, test } from '../support/yak.ts';

const description = (page: import('playwright/test').Page) => page.getByTestId('start-thread-description');

test.describe('a sandbox warmed while typing', () => {
    test('is asked for after a pause in typing, renewed every 20 seconds and released when the text goes', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        yak.answer('POST', '/sandbox-warmups', { json: { state: 'starting' } });

        await description(page).fill('Fix the flaky');
        await page.clock.runFor(200);
        await description(page).fill('Fix the flaky checkout test');
        await page.clock.runFor(400);

        const asked = await yak.waitForSent('POST', '/sandbox-warmups');
        expect(asked.body).toEqual({ repo: 'acme/app', holder: expect.any(String) });
        expect(yak.sentTo('POST', '/sandbox-warmups')).toHaveLength(1);

        await page.clock.runFor(20_000);
        await yak.waitForSent('POST', '/sandbox-warmups', 2);

        await description(page).fill('');
        const released = await yak.waitForSent('POST', '/sandbox-warmups/release');
        // Only this composer lets go; another tab of the person keeps its own hold.
        expect(released.body).toEqual({ holder: asked.body?.holder });
    });

    test('stops asking when the server has it turned off', async ({ yak, page }) => {
        await yak.open('new-thread/ready');
        yak.answer('POST', '/sandbox-warmups', { json: { state: 'off' } });

        await description(page).fill('Fix the flaky checkout test');
        await page.clock.runFor(400);
        await yak.waitForSent('POST', '/sandbox-warmups');
        await page.clock.runFor(60_000);

        expect(yak.sentTo('POST', '/sandbox-warmups')).toHaveLength(1);
    });
});
