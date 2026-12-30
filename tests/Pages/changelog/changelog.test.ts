import { expect, test } from '../support/yak.ts';

test.describe('the changelog', () => {
    test('shows each day with its features and smaller fixes', async ({ yak, page }) => {
        await yak.open('changelog');

        await expect(page.getByRole('heading', { level: 1 })).toHaveText("What's new in Yak");
        const today = page.getByTestId('changelog-day').filter({ hasText: 'Today' });
        await expect(today.getByTestId('changelog-feature')).toContainText('Example feature gamma');
        await expect(today.getByTestId('changelog-fixes')).toContainText('Smaller fixes');
        await expect(today.getByTestId('changelog-fixes')).toContainText('Example fix beta');

        const alpha = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature alpha' });
        await expect(alpha.locator('strong')).toHaveText('bold');
    });

    test('links a screenshot to the page the entry is about, with Open and the label at its foot', async ({ yak, page }) => {
        await yak.open('changelog');

        const alpha = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature alpha' });
        await expect(alpha.getByTestId('changelog-link')).toHaveAttribute('href', '/observations');
        await expect(alpha.getByTestId('changelog-link')).toContainText('Open Observations');
        await expect(alpha.getByTestId('changelog-image')).toHaveCount(0);
    });

    test('opens a screenshot full size when the entry has no link', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            for (const day of props.days) {
                for (const entry of day.features) {
                    entry.link = null;
                }
            }
        });

        const alpha = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature alpha' });
        await expect(alpha.getByTestId('changelog-image')).toHaveAttribute('href', '/images/changelog/alpha.webp');
        await expect(alpha.getByTestId('changelog-image')).toHaveAttribute('target', '_blank');
        await expect(alpha.getByTestId('changelog-link')).toHaveCount(0);
    });

    test('shows a narrow screenshot at its own size instead of scaling it up, and cuts a tall one off at 480px', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            for (const day of props.days) {
                for (const entry of day.features) {
                    entry.link = null;
                    entry.imageUrl = entry.imageUrl === null ? null : '/images/changelog/thread-states.webp';
                }
            }
        });

        const image = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature alpha' }).getByTestId('changelog-image');
        await expect(image.locator('img')).toHaveJSProperty('complete', true);
        await expect.poll(async () => (await image.locator('img').boundingBox())?.width).toBe(353);
        await expect.poll(async () => Math.round((await image.boundingBox())?.height ?? 0)).toBe(480);
    });

    test('fits a wide screenshot to the card', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            for (const day of props.days) {
                for (const entry of day.features) {
                    entry.link = null;
                    entry.imageUrl = entry.imageUrl === null ? null : '/images/changelog/observations-timeline.webp';
                }
            }
        });

        const feature = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature alpha' });
        await expect(feature.locator('img')).toHaveJSProperty('complete', true);
        const width = async () => Math.round((await feature.getByTestId('changelog-image').boundingBox())?.width ?? 0);
        const list = async () => Math.round((await feature.locator('ul').boundingBox())?.width ?? 0);
        await expect.poll(width).toBeGreaterThan(300);
        expect(await width()).toBe(await list());
    });

    test('shows a tile with the label and the path when there is a link but no screenshot', async ({ yak, page }) => {
        await yak.open('changelog');

        const tile = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature gamma' }).getByTestId('changelog-link');
        await expect(tile).toHaveAttribute('href', '/automations');
        await expect(tile).toContainText('Open Automations');
        await expect(tile).toContainText('/automations');
    });

    test('has no link control when the entry has no link and no screenshot', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            for (const day of props.days) {
                for (const entry of day.features) {
                    entry.link = null;
                }
            }
        });

        const gamma = page.getByTestId('changelog-feature').filter({ hasText: 'Example feature gamma' });
        await expect(gamma.getByTestId('changelog-link')).toHaveCount(0);
        await expect(gamma.getByTestId('changelog-image')).toHaveCount(0);
    });

    test('marks the last visit above the first day older than it', async ({ yak, page }) => {
        await yak.open('changelog');

        await expect(page.getByTestId('changelog-last-visit')).toHaveCount(1);
        const divider = page.locator('[data-testid="changelog-day"] + [data-testid="changelog-last-visit"] + [data-testid="changelog-day"]');
        await expect(divider).toContainText('Thursday');
    });

    test('has no last visit line when every day is newer or older than the visit', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            props.lastSeenAt = '2026-12-01T00:00:00+00:00';
        });
        await expect(page.getByTestId('changelog-day')).toHaveCount(2);
        await expect(page.getByTestId('changelog-last-visit')).toHaveCount(0);

        await yak.open('changelog', (props) => {
            props.lastSeenAt = '2026-12-12T12:00:00+00:00';
        });
        await expect(page.getByTestId('changelog-day')).toHaveCount(2);
        await expect(page.getByTestId('changelog-last-visit')).toHaveCount(0);
    });

    test('marks the features that came out after the last visit as new', async ({ yak, page }) => {
        await yak.open('changelog');
        const features = page.getByTestId('changelog-feature');

        await expect(features.filter({ hasText: 'Example feature gamma' }).getByTestId('changelog-new')).toHaveText('New');
        await expect(features.filter({ hasText: 'Example feature alpha' }).getByTestId('changelog-new')).toHaveCount(0);
    });

    test('has no last visit line and nothing new on a first visit', async ({ yak, page }) => {
        await yak.open('changelog-first-visit');

        await expect(page.getByTestId('changelog-new')).toHaveCount(0);

        await expect(page.getByTestId('changelog-day')).toHaveCount(2);
        await expect(page.getByTestId('changelog-last-visit')).toHaveCount(0);
    });

    test('says so when there are no changes, and offers earlier ones when there are more', async ({ yak, page }) => {
        await yak.open('changelog', (props) => {
            props.earlierUrl = '/changelog?before=2026-12-10';
        });
        await expect(page.getByTestId('changelog-earlier')).toHaveAttribute('href', '/changelog?before=2026-12-10');

        await yak.open('changelog', (props) => {
            props.days = [];
        });
        await expect(page.getByTestId('changelog-empty')).toHaveText('No changes yet.');
    });
});

test.describe("What's new in the rail", () => {
    test('has a dot while there is something unread, but not on the changelog itself', async ({ yak, page }) => {
        yak.serve('changelog');
        await yak.open('shell/repositories', (props) => {
            props.changelogUnread = true;
        });
        await expect(page.getByTestId('rail-changelog-dot')).toBeVisible();

        await page.getByTestId('rail-changelog').click();
        await expect(page).toHaveURL(/\/changelog$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText("What's new in Yak");
        await expect(page.getByTestId('rail-changelog')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('rail-changelog-dot')).toHaveCount(0);

        await page.goBack();
        await expect(page).toHaveURL(/\/repos$/);
        await expect(page.getByTestId('rail-changelog')).toBeVisible();
        await expect(page.getByTestId('rail-changelog-dot')).toHaveCount(0);
    });

    test('has no dot when nothing is unread', async ({ yak, page }) => {
        await yak.open('shell/repositories');

        await expect(page.getByTestId('rail-changelog')).toBeVisible();
        await expect(page.getByTestId('rail-changelog-dot')).toHaveCount(0);
    });
});

test.describe("What's new on a phone", () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('is in the navigation drawer, with the dot while something is unread', async ({ yak, page }) => {
        yak.serve('changelog');
        await yak.open('shell/repositories', (props) => {
            props.changelogUnread = true;
        });

        await page.getByTestId('mobile-nav-trigger').click();
        await expect(page.getByTestId('mobile-nav-changelog-dot')).toBeVisible();
        await page.getByTestId('mobile-nav-changelog').click();
        await expect(page).toHaveURL(/\/changelog$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText("What's new in Yak");
    });
});

test.describe("What's new on an unfolded phone on its side", () => {
    test.use({ viewport: { width: 951, height: 669 } });

    test('puts the date above the cards when the thread list leaves little room', async ({ yak, page }) => {
        await yak.open('changelog');
        await expect(page.getByTestId('sidebar')).toBeVisible();

        const day = page.getByTestId('changelog-day').first();
        const date = await day.getByRole('heading', { level: 2 }).boundingBox();
        const card = await day.getByTestId('changelog-feature').first().boundingBox();
        const room = await page.getByTestId('changelog-page').boundingBox();

        expect(card!.y).toBeGreaterThanOrEqual(date!.y + date!.height);
        expect(card!.width).toBeGreaterThan(room!.width * 0.9);
    });
});
