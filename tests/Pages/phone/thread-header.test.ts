import { expect, test } from '../support/yak.ts';
import { boxOf, expectTouchTarget, phone, shortPhone } from './helpers.ts';

test.describe('the header of a thread on a phone', () => {
    test.use(shortPhone);

    test('says how the pull request is doing in a row under the title, and leaves out the source and repository', async ({ yak, page }) => {
        await yak.open('thread/phone/finished');
        const row = page.getByTestId('phone-pull-request');
        await expect(row).toContainText('#42');
        await expect(row).toHaveAccessibleName('Pull request #42: Open. Show the details');
        await expectTouchTarget(row);
        await expect(page.getByTestId('thread-phone-pill')).toHaveCount(0);
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

        const rowBox = await boxOf(row);
        expect(rowBox.x).toBeGreaterThanOrEqual(0);
        expect(rowBox.x + rowBox.width).toBeLessThanOrEqual(375 + 0.5);
        await expect(page.getByTestId('thread-phone-source')).toHaveCount(0);
        await expect(page.getByTestId('thread-header-phone-meta')).toHaveCount(0);
        await expect(page.getByTestId('thread-phone-branch')).toHaveCount(0);
    });

    test('names a merged and a closed pull request', async ({ yak, page }) => {
        for (const [state, label] of [['merged', 'Merged'], ['closed', 'Closed']] as const) {
            await yak.open('thread/phone/finished', (props) => {
                props.pullRequest!.state = state;
                props.familyPullRequests[0].state = state;
            });
            await expect(page.getByTestId('phone-pull-request-state')).toHaveText(label);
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

    test('never prints "unknown" in the one-line header of a thread without a repository', async ({ yak, page }) => {
        await yak.open('thread/phone/finished', (props) => {
            props.thread.repo = 'unknown';
            props.thread.hasRepository = false;
        });
        await expect(page.getByTestId('thread-phone-pill')).toBeVisible();
        await expect(page.locator('header, [data-testid="thread-header"]').first()).not.toContainText('unknown');
        await expect(page.getByTestId('thread-header-phone-meta')).toHaveCount(0);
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
