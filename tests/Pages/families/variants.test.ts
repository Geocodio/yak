import type { Page } from 'playwright/test';
import { answerNoteStore, pickCard, serveFrames, showFromList } from '../files/helpers.ts';
import { expect, test } from '../support/yak.ts';

const compare = (page: Page) => page.getByTestId('compare-window');
const frameIn = (page: Page, variant: 'a' | 'b') => compare(page).getByTestId(`variants-pane-${variant}`).frameLocator('[data-testid="output-frame"]');
/** The width the page inside the frame is laid out at. */
const pageWidth = (page: Page, variant: 'a' | 'b') => frameIn(page, variant).locator('html').evaluate((element) => element.ownerDocument.defaultView!.innerWidth);

test('lets one person compare two pages and pick one', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1400, height: 900 });
    yak.answer('GET', /\/files\/.+/, { body: '<h1>A shared page</h1>', contentType: 'text/html' });
    await yak.open('thread/families/variants');

    await expect(page.getByTestId('variants-head')).toContainText('Which invite page do you like more?');
    await expect(page.getByTestId('variants-row-a')).toContainText('One long page');
    await expect(page.getByTestId('variants-card')).not.toContainText('asked by');
    await expect(page.getByTestId('decision-card')).toHaveCount(0);

    await page.getByTestId('variants-open-b').click();
    await expect(page.getByTestId('variants-pane-b')).toBeVisible();
    await expect(page.getByTestId('variants-pane-a')).toBeHidden();
    await expect(page.getByTestId('variants-row-b')).toHaveAttribute('data-shown', 'true');
    await expect(page.getByTestId('variants-row-a')).toHaveAttribute('data-shown', 'false');
    await page.getByTestId('variants-open-a').click();
    await expect(page.getByTestId('variants-pane-a')).toBeVisible();
    await expect(page.getByTestId('variants-prefer-a')).toHaveCount(0);

    // Both pages open the same view, so the picker offers them as one entry and the switch names them.
    await page.getByTestId('preview-target-picker').click();
    await expect(page.getByTestId('preview-target-menu').getByText('Compare 2 designs')).toHaveCount(1);
    await expect(page.locator('[data-testid^="preview-target-file:"]')).toHaveCount(1);
    await page.keyboard.press('Escape');
    await page.getByTestId('variants-segment-b').click();
    await expect(page.getByTestId('variants-segment-b')).toHaveAccessibleName('B: Three short steps');
    await expect(page.getByTestId('variants-pane-a')).toBeHidden();

    await page.getByTestId('variants-view-pick-b').click();
    const sent = await yak.waitForSent('POST', '/threads/thread01/decisions/1/pick');
    expect(sent.body).toMatchObject({ pick: 'b' });

    // The server tells everybody which page was picked.
    const event = structuredClone(yak.answers['/threads/thread01/events'].events[0].data);
    yak.append('decision', { ...event, pick: 'b', state: 'settled', pickedBy: event.raisedBy, pickedAt: '2026-03-02T09:31:00+00:00' });
    await expect(page.getByTestId('decision-outcome')).toContainText('Picked B: Three short steps.');

    // The picked design keeps its desktop layout, and shows at its real size on request.
    const picked = page.getByTestId('shared-file-view');
    const frame = picked.getByTestId('output-frame');
    await expect.poll(() => frame.evaluate((element: HTMLElement) => element.offsetWidth)).toBe(1280);
    expect((await frame.boundingBox())!.width).toBeLessThan(1280);
    await picked.getByTestId('page-size-real').click();
    await expect.poll(async () => (await frame.boundingBox())!.width).toBe(1280);
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(picked.getByTestId('page-size-fit')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
    await page.setViewportSize({ width: 1400, height: 900 });

    // After the pick the files are listed on their own again.
    await page.getByTestId('preview-target-picker').click();
    await expect(page.locator('[data-testid^="preview-target-file:"]')).toHaveCount(2);
});

test('one button opens both designs over the whole window, each as a desktop page', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    serveFrames(yak);
    await yak.open('thread/families/variants');

    await expect(page.getByTestId('variants-compare-open')).toHaveText('Compare side by side');
    await page.getByTestId('variants-compare-open').click();
    await expect(compare(page).getByTestId('variants-pane-a')).toBeVisible();
    await expect(compare(page).getByTestId('variants-pane-b')).toBeVisible();
    await expect(compare(page).getByTestId('variants-segment-both')).toHaveAttribute('aria-pressed', 'true');
    await expect.poll(() => pageWidth(page, 'a')).toBe(1280);
    await expect.poll(() => pageWidth(page, 'b')).toBe(1280);

    await page.keyboard.press('b');
    await expect(compare(page).getByTestId('variants-pane-a')).toBeHidden();
    await expect(compare(page).getByTestId('variants-segment-b')).toHaveAttribute('aria-pressed', 'true');

    await page.keyboard.press('Escape');
    await expect(compare(page)).toHaveCount(0);
    await expect(page.getByTestId('variants-row-b')).toHaveAttribute('data-shown', 'false');
});

test('shows one design at a time where two would be too small, and the whole desktop page on a phone', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    serveFrames(yak);
    await yak.open('thread/families/variants');

    await expect(page.getByTestId('variants-compare-open')).toHaveText('Compare A and B');
    await page.getByTestId('variants-compare-open').click();
    await expect(compare(page).getByTestId('variants-segment-both')).toHaveCount(0);
    await expect(compare(page).getByTestId('variants-pane-a')).toBeVisible();
    await expect(compare(page).getByTestId('variants-pane-b')).toBeHidden();
    await expect.poll(() => pageWidth(page, 'a')).toBe(1280);
    const frame = compare(page).getByTestId('variants-pane-a').getByTestId('output-frame');
    await expect.poll(async () => (await frame.boundingBox())!.width).toBeLessThan(390);

    await compare(page).getByTestId('page-size-real').click();
    await expect.poll(async () => (await frame.boundingBox())!.width).toBe(1280);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
});

test('pins a note where the person clicked on a page that is scaled down', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    serveFrames(yak);
    answerNoteStore(yak);
    await yak.open('thread/families/variants');
    yak.answers['/threads/thread01/notes'] = { notes: [], waitingSendKeys: [] };
    await page.getByTestId('variants-compare-open').click();
    const pane = compare(page).getByTestId('variants-pane-b');
    const heading = frameIn(page, 'b').locator('.cards article:nth-of-type(2) h3');

    await page.keyboard.press('n');
    await expect(compare(page).getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'true');
    await heading.click();
    // An n in the text of a note is only a letter.
    await page.getByTestId('note-editor-body').pressSequentially('Not n');
    await expect(compare(page).getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'true');
    await page.getByTestId('note-editor-body').fill('Make this wider.');
    await page.getByTestId('note-editor-save').click();
    await expect(pane.getByTestId('note-pin')).toBeVisible();

    // The pin sits on the top right corner of the element, wherever the scale puts that. This heading reaches the edge, and a pin stays inside it.
    const [pin, element] = [(await pane.getByTestId('note-pin').boundingBox())!, (await heading.boundingBox())!];
    expect(Math.abs(pin.x + pin.width / 2 - (element.x + element.width))).toBeLessThan(12);
    expect(Math.abs(pin.y + pin.height / 2 - element.y)).toBeLessThan(2);

    // Escape first ends the placing of a note, and only then closes the window.
    await compare(page).getByTestId('note-mode-toggle').click();
    await page.keyboard.press('Escape');
    await expect(compare(page).getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'false');
    await expect(compare(page)).toBeVisible();
});

test('names the two designs in the list of files, and opens each on its own', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1900, height: 900 });
    serveFrames(yak);
    await yak.open('thread/families/variants');
    const files = page.getByTestId('rail-shared-file');

    await expect(files.getByTestId('rail-shared-file-name')).toHaveText(['One long page', 'Three short steps']);
    await files.nth(1).getByTestId('shared-file-open').click();
    await expect(page.getByTestId('variants-pane-b')).toBeVisible();
    await expect(page.getByTestId('variants-pane-a')).toBeHidden();
    await files.nth(0).getByTestId('shared-file-open').click();
    await expect(page.getByTestId('variants-pane-a')).toBeVisible();
    await expect(page.getByTestId('variants-pane-b')).toBeHidden();
});

test('says that a design did not load, and loads it again', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    yak.answer('GET', '/files/*/raw', { status: 500, body: 'Server error', contentType: 'text/html' });
    await yak.open('thread/families/variants');

    await expect(page.getByTestId('design-picture-failed')).toHaveCount(2);
    await page.getByTestId('variants-compare-open').click();
    const failed = compare(page).getByTestId('variants-page-failed-a');
    await expect(failed).toContainText('This page did not load.');

    serveFrames(yak);
    await failed.getByRole('button', { name: 'Try again' }).click();
    await expect(failed).toHaveCount(0);
    await expect(frameIn(page, 'a').locator('.cards')).toBeVisible();
});

test('waits with Compare until both designs are there', async ({ yak, page }) => {
    await yak.open('thread/families/variants', (props) => void props.sharedFiles.pop());

    await expect(page.locator('[data-testid^="variants-missing-"]')).toHaveCount(1);
    await expect(page.getByTestId('variants-compare-open')).toBeDisabled();
    await expect(page.getByTestId('variants-mix')).toBeDisabled();
});

test('brings the pin of a note into view when a design at its real size is wider than its room', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1400, height: 900 });
    serveFrames(yak);
    answerNoteStore(yak);
    await yak.open('thread/families/variants');
    yak.answers['/threads/thread01/notes'] = { notes: [], waitingSendKeys: [] };
    const event = structuredClone(yak.answers['/threads/thread01/events'].events[0].data);
    yak.append('decision', { ...event, pick: 'b', state: 'settled', pickedBy: event.raisedBy, pickedAt: '2026-03-02T09:31:00+00:00' });
    await expect(page.getByTestId('decision-outcome')).toBeVisible();
    await page.getByTestId('decision-outcome-view').click();
    const stage = page.getByTestId('shared-file-view').getByTestId('output-stage');
    await pickCard(page);
    await page.getByTestId('note-editor-body').fill('Make this wider.');
    await page.getByTestId('note-editor-save').click();
    await expect(stage.getByTestId('note-pin')).toBeVisible();

    await page.getByTestId('page-size-real').click();
    await expect(stage.getByTestId('note-pin')).not.toBeInViewport();
    await showFromList(page, 1);
    await expect(stage.getByTestId('note-pin')).toBeInViewport({ ratio: 1 });
    await expect(page.getByTestId('note-pin-bubble')).toBeVisible();
});
