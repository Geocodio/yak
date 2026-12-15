import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const popout = { title: 'Example feature gamma', lineHtml: '<p>One <strong>point</strong>.</p>', imageUrl: null, moreCount: 0, releasedAt: '2026-12-12T00:00:00+00:00' };

async function waitForCard(page: Page): Promise<void> {
    await expect(page.getByTestId('whats-new')).toHaveCount(0);
    await page.clock.fastForward(2100);
}

test.describe("the What's new card", () => {
    test('appears after the delay with the title and first point, and never takes the focus', async ({ yak, page }) => {
        await yak.open('shell/repositories', (props) => {
            props.changelogUnread = true;
            props.changelogPopout = popout;
        });
        await waitForCard(page);

        const card = page.getByRole('dialog', { name: 'New in Yak' });
        await expect(card).toContainText('New since your last visit');
        await expect(card).toContainText('Example feature gamma');
        await expect(card.locator('strong')).toHaveText('point');
        await expect(card.getByTestId('whats-new-image')).toHaveCount(0);
        await expect(card.getByTestId('whats-new-more')).toHaveText('');
        await expect(card.getByTestId('whats-new-link')).toHaveAttribute('href', '/changelog');
        expect(await page.evaluate(() => document.activeElement === document.body || document.activeElement === null)).toBe(true);
    });

    test('shows the screenshot only when there is one, and the number of others only when there are some', async ({ yak, page }) => {
        await yak.open('shell/repositories', (props) => {
            props.changelogPopout = { ...popout, imageUrl: '/images/changelog/alpha.webp', moreCount: 2 };
        });
        await waitForCard(page);

        await expect(page.getByTestId('whats-new-image')).toHaveAttribute('src', '/images/changelog/alpha.webp');
        await expect(page.getByTestId('whats-new-more')).toHaveText('and 2 more');
    });

    test('hides at once on Close and tells the server', async ({ yak, page }) => {
        await yak.open('shell/repositories', (props) => {
            props.changelogPopout = popout;
        });
        await waitForCard(page);

        await page.getByRole('button', { name: 'Close' }).click();

        await expect(page.getByTestId('whats-new')).toHaveCount(0);
        await yak.waitForSent('POST', '/changelog/dismiss');
    });

    test('hides on Escape and tells the server', async ({ yak, page }) => {
        await yak.open('shell/repositories', (props) => {
            props.changelogPopout = popout;
        });
        await waitForCard(page);

        await page.keyboard.press('Escape');

        await expect(page.getByTestId('whats-new')).toHaveCount(0);
        await yak.waitForSent('POST', '/changelog/dismiss');
    });

    test('opens the changelog from its link', async ({ yak, page }) => {
        yak.serve('changelog');
        await yak.open('shell/repositories', (props) => {
            props.changelogPopout = popout;
        });
        await waitForCard(page);

        await page.getByTestId('whats-new-link').click();

        await expect(page).toHaveURL(/\/changelog$/);
        await expect(page.getByTestId('whats-new')).toHaveCount(0);
    });

    test('stays away from the changelog page', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            props.changelogPopout = popout;
        });
        await page.clock.fastForward(2100);

        await expect(page.getByTestId('rail-changelog')).toBeVisible();
        await expect(page.getByTestId('whats-new')).toHaveCount(0);
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

        test('is not shown', async ({ yak, page }) => {
            await yak.open('shell/repositories', (props) => {
                props.changelogPopout = popout;
            });
            await page.clock.fastForward(2100);

            await expect(page.getByTestId('whats-new')).toBeHidden();
        });
    });
});
