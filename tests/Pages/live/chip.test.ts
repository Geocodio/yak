import { connect, expect, test } from '../support/yak.ts';
import { chip, face, openFile, openPreview, openTeam, twoPeople } from './helpers.ts';
import { priya } from '../support/yak.ts';

test('tells Jane where Priya is, and opens the file on Join them', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(other);

    await expect(chip(page)).toContainText('Priya is in board.html');
    await expect(page.getByTestId('shared-file-view')).toHaveCount(0);

    await page.getByTestId('live-join-chip-button').click();

    await expect(page.getByTestId('shared-file-view')).toBeVisible();
    await expect(chip(page)).toHaveCount(0);
});

test('tells a person who joins later where the others are', async ({ yak, join, page }) => {
    const other = await join();
    await openTeam(other, priya);
    await openFile(other);

    await openTeam(yak);

    await expect(chip(page)).toContainText('Priya is in board.html');
});

test('hides the chip when the teammate closes Preview', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(other);
    await expect(chip(page)).toBeVisible();

    await other.page.getByTestId('thread-dock-toggle-preview').click();

    await expect(chip(page)).toHaveCount(0);
    await expect(face(page, priya.id)).not.toHaveAttribute('data-followable');
});

test('shows no chip to a person who has the same output open', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(other);
    await openFile(yak);

    await expect(face(page, priya.id)).toHaveAttribute('data-followable', 'true');
    await expect(face(other.page, 1)).toHaveAttribute('data-followable', 'true');
    await expect(chip(page)).toHaveCount(0);
    await expect(chip(other.page)).toHaveCount(0);
});

test('offers Follow Priya on hover and the name again once she closes the output, on the same face', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    const priyaFace = face(page, priya.id);
    const sameFace = await priyaFace.elementHandle();
    await openFile(other);
    await expect(priyaFace).toHaveAttribute('data-followable', 'true');

    await priyaFace.hover();
    await expect(page.getByRole('tooltip')).toContainText('Follow Priya');
    await page.getByTestId('thread-composer-input').hover();

    await other.page.getByTestId('thread-dock-toggle-preview').click();
    await expect(priyaFace).not.toHaveAttribute('data-followable');
    await priyaFace.hover();

    await expect(page.getByRole('tooltip')).toContainText('Priya Shah');
    expect(await page.evaluate(({ element, testId }) => document.querySelector(`[data-testid="thread-presence"] [data-person-id="${testId}"]`) === element, { element: sameFace, testId: priya.id })).toBe(true);
});

test('keeps the end of the conversation clear of the Join them chip', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(other);
    await expect(chip(page)).toBeVisible();
    const gap = () => page.evaluate(() => {
        const above = document.querySelector('[data-testid="thread-composer"]')?.previousElementSibling as HTMLElement;

        return (document.querySelector('[data-testid="live-join-chip"]') as HTMLElement).getBoundingClientRect().top - above.getBoundingClientRect().bottom;
    });
    await expect.poll(() => gap()).toBeGreaterThanOrEqual(0);

    await other.page.getByTestId('thread-composer-input').pressSequentially('a question');

    await expect(page.getByTestId('thread-typing')).toBeVisible();
    await expect(chip(page)).toBeVisible();
    await expect.poll(() => gap()).toBeGreaterThanOrEqual(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('joins a teammate with one tap', async ({ yak, browser, live, page }) => {
        // The teammate sits at a desktop; only Jane holds a phone.
        const context = await browser.newContext({ baseURL: 'http://yak.test', serviceWorkers: 'block', viewport: { width: 1280, height: 800 } });
        const other = await connect(context, live);
        await openTeam(yak);
        await openTeam(other, priya);
        await openFile(other);

        await chip(page).getByTestId('live-join-chip-button').tap();

        await expect(page.getByTestId('shared-file-view')).toBeVisible();
        await context.close();
    });
});
