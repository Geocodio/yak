import { expect, test } from '../support/yak.ts';
import { boxOf, phone, shortPhone } from './helpers.ts';

test.describe('the header of a thread on a phone', () => {
    test.use(shortPhone);

    test('names the pull request, and keeps the pill whole while the source line truncates', async ({ yak, page }) => {
        await yak.open('thread/phone/finished');
        const pill = page.getByTestId('thread-phone-pill');
        await expect(pill).toHaveText('#42 Open');

        const meta = await boxOf(page.getByTestId('thread-header-phone-meta'));
        const pillBox = await boxOf(pill);
        expect(pillBox.x + pillBox.width).toBeLessThanOrEqual(meta.x + meta.width + 0.5);
        await expect.poll(() => pill.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);

        const source = page.getByTestId('thread-phone-source');
        await expect(source).toContainText('a-deliberately-long-channel-name');
        await expect.poll(() => source.evaluate((element) => element.scrollWidth > element.clientWidth || getComputedStyle(element).textOverflow === 'ellipsis')).toBe(true);
        await expect(page.getByTestId('thread-phone-branch')).toHaveCount(0);
    });

    test('names a merged and a closed pull request', async ({ yak, page }) => {
        for (const [state, label] of [['merged', '#42 Merged'], ['closed', '#42 Closed']] as const) {
            await yak.open('thread/phone/finished', (props) => {
                props.pullRequest!.state = state;
                props.familyPullRequests[0].state = state;
            });
            await expect(page.getByTestId('thread-phone-pill')).toHaveText(label);
        }
    });

    test('says why the thread stopped, what it waits for, and that it closed', async ({ yak, page }) => {
        const pill = page.getByTestId('thread-phone-pill');

        await yak.open('thread/phone/stopped');
        await expect(pill).toHaveText('CI failed');

        await yak.open('thread/phone/co-owner');
        await expect(pill).toHaveText('PR held for a co-owner');

        await yak.open('thread/phone/finished', (props) => {
            props.thread.status = 'closed';
        });
        await expect(pill).toHaveText('Closed');

        await yak.open('thread/phone/finished', (props) => {
            props.thread.status = 'closed';
            props.familyPullRequests[0].state = 'merged';
        });
        await expect(pill).toHaveText('Merged');
    });

    test('never prints "unknown" for a thread without a repository', async ({ yak, page }) => {
        await yak.open('thread/phone/finished', (props) => {
            props.thread.repo = 'unknown';
            props.thread.hasRepository = false;
        });
        const meta = page.getByTestId('thread-header-phone-meta');
        await expect(meta).toContainText('Slack');
        await expect(meta).not.toContainText('unknown');
    });

    test('shows the steps near the current one while work stopped or runs, and no row when finished or waiting for a person', async ({ yak, page }) => {
        const labels = page.getByTestId('thread-progress-row').locator('li:visible');

        await yak.open('thread/phone/stopped');
        await expect(labels).toHaveText(['Working (done)', 'Pushed (in progress)', 'CI failed (failed)', 'Pull request (not yet)']);
        await expect(page.getByTestId('thread-progress-row').locator('li[data-state="failed"]')).toContainText('CI failed');
        const row = await boxOf(page.getByTestId('thread-progress-row'));
        const last = await boxOf(labels.last());
        expect(last.x + last.width).toBeLessThanOrEqual(row.x + row.width + 0.5);
        await expect.poll(() => page.getByTestId('thread-progress-row').evaluate((element) => element.scrollWidth <= element.clientWidth + 1)).toBe(true);

        await yak.open('thread/phone/running');
        await expect(page.getByTestId('thread-progress-row').locator('li:visible', { hasText: 'Working' })).toBeVisible();
        await expect(page.getByTestId('thread-progress-row').locator('li:visible').filter({ hasText: /^Done/ })).toHaveCount(0);

        await yak.open('thread/phone/finished');
        await expect(page.getByTestId('thread-composer')).toBeVisible();
        await expect(page.getByTestId('thread-progress-row')).toBeHidden();

        await yak.open('thread/phone/co-owner');
        await expect(page.getByTestId('card-co-owner')).toBeVisible();
        await expect(page.getByTestId('thread-progress-row')).toBeHidden();
    });

    test('also fits the progress row on the common phone', async ({ yak, page }) => {
        await page.setViewportSize(phone.viewport);
        await yak.open('thread/phone/stopped');
        const row = page.getByTestId('thread-progress-row');
        await expect.poll(() => row.evaluate((element) => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
    });
});

test.describe('a long request', () => {
    test('folds on a phone and unfolds with Show the full request, and does not fold on a desktop', async ({ yak, page }) => {
        await page.setViewportSize(phone.viewport);
        await yak.open('thread/phone/finished');
        const expand = page.getByTestId('thread-message-expand');
        await expect(expand).toHaveText('Show the full request');
        expect((await boxOf(expand)).height).toBeGreaterThanOrEqual(43.5);
        const before = await boxOf(page.getByTestId('thread-message').first());

        await expand.click();
        await expect(expand).toHaveCount(0);
        expect((await boxOf(page.getByTestId('thread-message').first())).height).toBeGreaterThan(before.height);

        await page.setViewportSize({ width: 1024, height: 800 });
        await yak.open('thread/phone/finished');
        await expect(page.getByTestId('thread-message').first()).toBeVisible();
        await expect(expand).toBeHidden();
    });
});
