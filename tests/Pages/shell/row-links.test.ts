import { expect, test } from '../support/yak.ts';
import { modifierClicks, recordWindowOpen } from './helpers.ts';

test('a modifier click and a middle click on a repository row open it in a new tab', async ({ yak, page }) => {
    await yak.open('shell/repositories');
    const opened = await recordWindowOpen(page);
    const row = page.getByTestId('repo-row-acme/app').locator('td').first();
    await expect(row).toBeVisible();

    for (const { options } of modifierClicks) {
        await row.click(options);
    }

    await expect.poll(opened).toEqual(Array(3).fill('/repos/acme/app/edit'));
    expect(new URL(page.url()).pathname).toBe('/repos');
});

test('a setup history row opens its run', async ({ yak, page }) => {
    await yak.open('shell/repository-sandbox');
    const row = page.getByTestId('setup-history-row-setup-row-link');

    await row.locator('td:nth-child(3)').click();

    const run = await yak.waitForSent('GET', /\/repos\/acme\/api\/runs\/[a-z0-9]+$/);
    expect(run.path).toBe(yak.props.setupHistory[0].url);
});
