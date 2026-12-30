import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

/** What Caddy answers while the deploy replaces the web container. */
const down = { status: 503, headers: { 'X-Yak-Updating': '1' }, json: { error: 'unavailable', message: 'Yak is updating. Try again in a moment.' } };
const card = (page: Page) => page.getByTestId('updating-card');
const toasts = (page: Page) => page.getByLabel('Notifications');

const openReviews = (page: Page) => page.getByRole('link', { name: 'Reviews' }).first().click();

/** Takes Yak down under an open page, and lets the page find out with a visit to another page. */
async function takeDown(yak: Yak): Promise<{ bringBack(): void }> {
    let isDown = true;
    yak.answer('GET', '/up', () => (isDown ? down : { body: 'ok' }));
    yak.answer('GET', '/reviews', () => (isDown ? down : undefined));
    await openReviews(yak.page);

    return { bringBack: () => (isDown = false) };
}

test('an update shows one card with no error, and the card goes when Yak is back', async ({ yak, page }) => {
    await yak.open('thread/cards/ready-for-pull-request');
    const server = await takeDown(yak);

    await expect(card(page)).toContainText('Yak is updating');
    await expect(card(page)).toContainText('You can keep reading this page.');
    await expect(toasts(page).getByText('Something went wrong on the server.')).toHaveCount(0);

    await page.clock.runFor(3000);
    await yak.waitForSent('GET', '/up');
    await expect(card(page)).toBeVisible();

    server.bringBack();
    await page.clock.runFor(3000);
    await expect(card(page)).toHaveCount(0);
});

test('a page whose data was already there but whose script does not load shows the card too, and then asks for a reload', async ({ yak, page }) => {
    yak.expectedErrors = /dynamically imported module|503/;
    let isDown = true;
    yak.serve('reviews/list');
    yak.answer('GET', '/up', () => (isDown ? down : { body: 'ok' }));
    await yak.open('settings/profile');
    await page.route('**/build/assets/*.js', (route) => route.fulfill(down));
    await openReviews(page);
    await expect(card(page)).toContainText('Yak is updating');

    // The browser does not ask for the script again, so the page has to load anew.
    isDown = false;
    await page.clock.runFor(4000);
    await expect(card(page)).toHaveCount(0);
    await expect(page.getByTestId('new-version-reload')).toBeVisible();
});

test('an update that takes longer than usual says so and offers to try now', async ({ yak, page }) => {
    await yak.open('thread/cards/ready-for-pull-request');
    const server = await takeDown(yak);
    await expect(card(page)).toBeVisible();

    await page.clock.fastForward(5 * 60_000);
    await expect(card(page)).toContainText('The update takes longer than usual');

    server.bringBack();
    await page.getByTestId('updating-try-now').click();
    await expect(card(page)).toHaveCount(0);
});

test('a server error without an update stays an error', async ({ yak, page }) => {
    await yak.open('thread/cards/ready-for-pull-request');
    yak.answer('GET', '/reviews', { status: 502 });
    await openReviews(page);

    await expect(toasts(page).getByText('Something went wrong on the server.')).toBeVisible();
    await expect(card(page)).toHaveCount(0);
});

test('something that was sent during an update may not be saved, and the card says so', async ({ yak, page }) => {
    await yak.open('settings/profile');
    yak.answer('POST', '/settings/profile/email-addresses', down);

    await page.getByTestId('add-email-address').fill('jane@new.example.com');
    await page.getByRole('button', { name: 'Add address' }).click();

    await expect(card(page)).toContainText('Your last action may not be saved. Check it when Yak is back.');
});

test('the warning that an action may not be saved stays when Yak is back, until the person dismisses it', async ({ yak, page }) => {
    let isDown = true;
    yak.answer('GET', '/up', () => (isDown ? down : { body: 'ok' }));
    await yak.open('settings/profile');
    yak.answer('POST', '/settings/profile/email-addresses', down);
    await page.getByTestId('add-email-address').fill('jane@new.example.com');
    await page.getByRole('button', { name: 'Add address' }).click();
    await expect(card(page)).toContainText('Yak is updating');

    isDown = false;
    await page.clock.runFor(3000);
    await expect(card(page)).toContainText('Yak is back');
    await page.clock.runFor(10_000);
    await expect(card(page)).toContainText('Your last action may not be saved. Check it now.');

    await page.getByTestId('updating-dismiss').click();
    await expect(card(page)).toHaveCount(0);
});

test('a hidden tab that also missed a script keeps the warning and does not reload itself', async ({ yak, page }) => {
    yak.expectedErrors = /dynamically imported module|503/;
    let isDown = true;
    yak.serve('reviews/list');
    yak.answer('GET', '/up', () => (isDown ? down : { body: 'ok' }));
    yak.answer('POST', '/settings/profile/email-addresses', down);
    await yak.open('settings/profile');
    await page.route('**/build/assets/*.js', (route) => route.fulfill(down));
    await openReviews(page);
    await expect(card(page)).toContainText('Yak is updating');
    await page.getByTestId('add-email-address').fill('jane@new.example.com');
    await page.getByRole('button', { name: 'Add address' }).click();
    await expect(card(page)).toContainText('Your last action may not be saved.');

    let loads = 0;
    page.on('load', () => loads++);
    // Text in a field holds the page too, so only the warning is left to do it here.
    const fields = page.locator('input:not([type=checkbox])');
    await expect(fields).toHaveCount(4);
    for (const field of await fields.all()) {
        await field.fill('');
        await expect(field).toHaveValue('');
    }
    await page.evaluate(() => Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' }));
    isDown = false;
    await page.clock.runFor(4000);
    await expect(card(page)).toContainText('Yak is back');
    await page.clock.runFor(2000);
    await expect(card(page)).toContainText('Your last action may not be saved. Check it now.');
    expect(loads).toBe(0);

    await page.getByTestId('updating-dismiss').click();
    await expect(page.getByTestId('new-version-reload')).toBeVisible();
});

test('on a phone the card is at the top', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('settings/profile');
    yak.answer('POST', '/settings/profile/email-addresses', down);
    await page.getByTestId('add-email-address').fill('jane@new.example.com');
    await page.getByRole('button', { name: 'Add address' }).click();

    await expect(card(page)).toBeInViewport();
    expect((await card(page).boundingBox())?.y).toBeLessThan(100);
});

test('the page that Caddy serves during an update opens Yak by itself when it is back', async ({ yak, page }) => {
    const root = join(import.meta.dirname, '../../..');
    const html = readFileSync(join(root, 'ansible/roles/ssl/templates/updating.html.j2'), 'utf8')
        .replaceAll(/\{\{ lookup\('file', playbook_dir ~ '\/\.\.\/([^']+)'\) \}\}/g, (_, file: string) => readFileSync(join(root, file), 'utf8'));
    let isDown = true;
    yak.serve('settings/profile');
    yak.answer('GET', '/up', () => (isDown ? down : { body: 'ok' }));
    yak.answer('GET', '/settings/profile', () => (isDown ? { status: 503, contentType: 'text/html', body: html } : undefined));
    await page.clock.install();
    await page.goto('/settings/profile');

    await expect(page.getByRole('heading', { name: 'Yak is updating' })).toBeVisible();
    await expect(page.locator('#yak path').first()).toBeAttached();
    await page.clock.fastForward(5 * 60_000);
    await expect(page.getByRole('heading', { name: 'The update takes longer than usual' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Try now' })).toBeVisible();

    isDown = false;
    await page.clock.runFor(4000);
    await expect(page.getByTestId('app-shell')).toBeVisible();
});
