import { expect, jane, priya, test } from '../support/yak.ts';
import { answerNoteSaved, cardSelector, countPointerReports, cursor, expectNoLiveLayer, face, flushLive, frameOf, hoverCard, openApp, openFile, openTeam, otherCardSelector, pickTarget, pointAtCard, pointerToggle, twoPeople, whispersOf } from './helpers.ts';

test('puts a teammate\'s pointer on the same element at another width and scroll', async ({ yak, join }) => {
    const other = await twoPeople(yak, join);
    await other.page.setViewportSize({ width: 1600, height: 800 });
    await openFile(yak);
    await openFile(other);
    await frameOf(other.page).locator('body').evaluate(() => window.scrollTo(0, 200));

    await pointAtCard(other.page, () => expect(cursor(yak.page)).toHaveAttribute('data-person-id', String(priya.id)));

    // The pointer glides to its place, so it counts once it has arrived.
    await expect.poll(async () => {
        const card = (await frameOf(yak.page).locator(cardSelector).boundingBox())!;
        const pointer = (await cursor(yak.page).boundingBox())!;

        return pointer.x >= card.x - 1 && pointer.x <= card.x + card.width + 1 && pointer.y >= card.y - 1 && pointer.y <= card.y + card.height + 1;
    }).toBe(true);
});

test('fades a pointer that stops and removes it when its owner leaves the file', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);

    await pointAtCard(other.page, () => expect(cursor(page)).toHaveAttribute('data-idle', 'false'));
    await page.clock.fastForward(4000);
    await expect(cursor(page)).toHaveAttribute('data-idle', 'true');

    await pickTarget(other.page, 'app');

    await expect(cursor(page)).toHaveCount(0);
});

test('shows the pointer toggle before the first pointer leaves', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(other);
    await openFile(yak);

    await expect(pointerToggle(page)).toHaveAttribute('aria-label', 'Pointer visible');
    expect(whispersOf(yak, 'cursor')).toEqual([]);

    await pointAtCard(page, async () => expect(whispersOf(yak, 'cursor')).not.toEqual([]));
});

test('stops sending the pointer when Pointer visible is turned off', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);
    await pointAtCard(page, () => expect(cursor(other.page)).toBeVisible());

    await pointerToggle(page).click();

    await expect(pointerToggle(page)).toHaveAttribute('aria-label', 'Pointer hidden');
    await expect(pointerToggle(page)).toHaveAttribute('aria-pressed', 'false');
    await expect(cursor(other.page)).toHaveCount(0);
    yak.live.whispers.length = 0;
    await hoverCard(page, otherCardSelector);
    await hoverCard(page);
    await flushLive(page);

    expect(whispersOf(yak, 'cursor').filter((whisper) => whisper.data.anchor !== null)).toEqual([]);
    await expect(cursor(other.page)).toHaveCount(0);
});

test('sends no pointer while the teammate is in the conversation only', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(other);
    await expect(face(other.page, jane.id)).toBeVisible();

    await hoverCard(other.page, otherCardSelector);
    await hoverCard(other.page);
    await flushLive(other.page);

    expect(whispersOf(yak, 'cursor')).toEqual([]);
    await expect(pointerToggle(other.page)).toHaveCount(0);
    await expect(cursor(page)).toHaveCount(0);
});

test('shows no pointers on an earlier version', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);
    await expect(pointerToggle(page)).toBeVisible();

    await page.getByTestId('shared-file-version-pill').click();
    await page.getByTestId('shared-file-version-1').click();
    await other.page.getByTestId('shared-file-version-pill').click();
    await other.page.getByTestId('shared-file-version-1').click();
    await expect(frameOf(page).locator(cardSelector)).toBeVisible();
    await expect(pointerToggle(page)).toHaveCount(0);
    yak.live.whispers.length = 0;
    await hoverCard(page, otherCardSelector);
    await hoverCard(page);
    await flushLive(page);

    expect(whispersOf(yak, 'cursor')).toEqual([]);
    await expect(cursor(other.page)).toHaveCount(0);
    await expect(pointerToggle(other.page)).toHaveCount(0);
});

test('shows the cursor with its note marker while its owner is in note mode', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);
    await other.page.getByTestId('note-mode-toggle').click();

    await pointAtCard(other.page, () => expect(cursor(page)).toHaveAttribute('data-mode', 'note'));

    await expect(cursor(page).locator('.live-cursor-note')).toBeVisible();
});

test('jumps without a glide when the person prefers reduced motion', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openFile(yak);
    await openFile(other);

    await pointAtCard(other.page, () => expect(cursor(page)).toBeVisible());

    // The page's reduced-motion reset rounds every duration down to a hundred thousandth of a second.
    expect(await cursor(page).evaluate((element) => parseFloat(getComputedStyle(element).transitionDuration))).toBeLessThan(0.001);
});

test('shows a teammate\'s pointer on the running app', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openApp(yak);
    await openApp(other);

    await expect(async () => {
        await frameOf(other.page).locator('li:nth-of-type(2)').hover();
        await frameOf(other.page).locator('#marta').hover();
        await expect(cursor(page)).toHaveAttribute('data-person-id', String(priya.id), { timeout: 1000 });
    }).toPass();

    await expect(cursor(page)).toContainText('Priya');
    await expect(pointerToggle(page)).toHaveAttribute('aria-label', 'Pointer visible');
});

test('sends nothing and shows nothing new to a person alone on a shared file', async ({ yak, page }) => {
    await openTeam(yak);
    answerNoteSaved(yak);
    await openFile(yak);
    const reports = await countPointerReports(page);

    for (let count = 0; count < 5; count++) {
        await hoverCard(page, otherCardSelector);
        await hoverCard(page);
    }
    await page.getByTestId('note-mode-toggle').click();
    await frameOf(page).locator(cardSelector).click();
    await page.getByTestId('note-editor-body').fill('A note typed alone');
    await page.getByTestId('note-editor-save').click();
    await expect(page.getByTestId('note-pin')).toHaveCount(2);
    await flushLive(page);

    expect(yak.live.whispers).toEqual([]);
    expect(await reports()).toBe(0);
    await expectNoLiveLayer(page);
});

test('sends nothing to the channel for one person in two tabs', async ({ yak, join, page }) => {
    const second = await join();
    await openTeam(yak);
    await openTeam(second);
    await openFile(yak);
    await openFile(second);
    const reports = await countPointerReports(page);

    for (let count = 0; count < 10; count++) {
        await hoverCard(page, otherCardSelector);
        await hoverCard(page);
    }
    await page.getByTestId('note-mode-toggle').click();
    await frameOf(page).locator(cardSelector).click();
    await page.getByTestId('note-editor-body').fill('Typed in the first tab');
    await expect(page.getByTestId('note-editor-body')).toHaveValue('Typed in the first tab');
    await flushLive(page);
    await flushLive(second.page);

    expect(yak.live.whispers).toEqual([]);
    expect(await reports()).toBe(0);
    await expectNoLiveLayer(page);
    await expectNoLiveLayer(second.page);
});

test('sends nothing and shows nothing new to a person alone on the running app', async ({ yak, page }) => {
    await openTeam(yak);
    await openApp(yak);

    await frameOf(page).locator('#marta').hover();
    await page.getByTestId('note-mode-toggle').click();
    await frameOf(page).locator('#marta').click();
    await page.getByTestId('note-editor-body').fill('A note typed alone');
    await page.getByTestId('note-editor-save').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    expect(sent.body.body).toBe('A note typed alone');
    await flushLive(page);
    expect(yak.live.whispers).toEqual([]);
    await expectNoLiveLayer(page);
});

test('keeps the Preview bar on one line at 1280 px with two people on the running app', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openApp(yak);
    await openApp(other);

    await expect(pointerToggle(page)).toBeVisible();
    const toolbar = page.getByTestId('preview-toolbar');
    await expect.poll(() => toolbar.evaluate((element) => (element as HTMLElement).offsetHeight)).toBeLessThan(52);
    await expect.poll(() => toolbar.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
    await expect.poll(() => page.getByTestId('preview-path').evaluate((element) => element.getBoundingClientRect().width)).toBeGreaterThanOrEqual(24);
});
