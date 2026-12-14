import { expect, jane, priya, test, type Yak } from '../support/yak.ts';
import { cursor, dock, face, followChip, openFile, openSource, pickTarget, pointAtCard, scrollFraction, scrollFrameTo, serveSource, twoPeople } from './helpers.ts';

/** Priya has the file open, scrolled to 60 percent; Jane is on the conversation. */
async function priyaScrolledOnFile(yak: Yak, join: () => Promise<Yak>): Promise<Yak> {
    const other = await twoPeople(yak, join);
    await openFile(other);
    await scrollFrameTo(other.page, 0.6);
    await expect(face(yak.page, priya.id)).toHaveAttribute('data-followable', 'true');

    return other;
}

test('follows a teammate onto the file they have open and shares their scroll', async ({ yak, join, page }) => {
    const other = await priyaScrolledOnFile(yak, join);

    await face(page, priya.id).click();

    await expect(followChip(page)).toContainText('Following Priya · same page');
    await expect(dock(page)).toHaveAttribute('data-following-person-id', String(priya.id));
    await expect(page.getByTestId('shared-file-view')).toBeVisible();
    await expect.poll(async () => Math.abs((await scrollFraction(page)) - 0.6)).toBeLessThan(0.05);

    await scrollFrameTo(other.page, 0);

    await expect.poll(() => scrollFraction(page)).toBeLessThan(0.05);
});

test('ends following with one click on Stop or on the same face', async ({ yak, join, page }) => {
    const other = await priyaScrolledOnFile(yak, join);
    await face(page, priya.id).click();
    await expect(followChip(page)).toBeVisible();
    await expect.poll(async () => Math.abs((await scrollFraction(page)) - 0.6)).toBeLessThan(0.05);

    await page.getByTestId('live-follow-stop').click();

    await expect(followChip(page)).toHaveCount(0);
    await expect(dock(page)).not.toHaveAttribute('data-following-person-id');
    const position = await scrollFraction(page);
    await scrollFrameTo(other.page, 0.1);
    await page.clock.fastForward(1000);
    expect(Math.abs((await scrollFraction(page)) - position)).toBeLessThan(0.02);

    await face(page, priya.id).click();
    await expect(followChip(page)).toBeVisible();
    await face(page, priya.id).click();
    await expect(followChip(page)).toHaveCount(0);
});

test('ends following when the person picks another target', async ({ yak, join, page }) => {
    await priyaScrolledOnFile(yak, join);
    await face(page, priya.id).click();
    await expect(followChip(page)).toBeVisible();

    await pickTarget(page, 'app');

    await expect(followChip(page)).toHaveCount(0);
    await expect(dock(page)).not.toHaveAttribute('data-following-person-id');
});

test('ends following when the person closes the view', async ({ yak, join, page }) => {
    await priyaScrolledOnFile(yak, join);
    await face(page, priya.id).click();
    await expect(followChip(page)).toBeVisible();

    await page.getByTestId('thread-dock-toggle-preview').click();

    await expect(followChip(page)).toHaveCount(0);
    await expect(dock(page)).toHaveCount(0);
});

test('ends following and clears the cursor when the teammate leaves', async ({ yak, join, page }) => {
    const other = await priyaScrolledOnFile(yak, join);
    await face(page, priya.id).click();
    await pointAtCard(other.page, () => expect(cursor(page)).toBeVisible());
    await expect(followChip(page)).toBeVisible();

    await other.page.goto('about:blank');

    await expect(followChip(page)).toHaveCount(0);
    await expect(cursor(page)).toHaveCount(0);
    await expect(dock(page)).not.toHaveAttribute('data-following-person-id');
});

test('does not offer to follow a teammate who has no output open', async ({ yak, join, page }) => {
    await twoPeople(yak, join);

    await expect(face(page, priya.id)).toBeVisible();
    await expect(face(page, priya.id)).not.toHaveAttribute('data-followable');
});

test('follows a teammate into a code file', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    serveSource(yak);
    serveSource(other);
    await openSource(other.page);
    await expect(face(page, priya.id)).toHaveAttribute('data-followable', 'true');

    await face(page, priya.id).click();

    await expect(page.locator('[data-testid="file-editor"]')).toContainText('three');
    await expect(followChip(page)).toContainText('Following Priya · same page');
});

test('keeps following while the teammate opens another source file', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    const files = { 'a.txt': 'one\ntwo\nthree\n', 'b.txt': 'four\nfive\nsix\n' };
    serveSource(yak, files);
    serveSource(other, files);
    await openSource(other.page);
    await expect(face(page, priya.id)).toHaveAttribute('data-followable', 'true');
    await face(page, priya.id).click();
    await expect(followChip(page)).toBeVisible();
    await expect(page.getByTestId('files-open-path')).toContainText('a.txt');

    await other.page.locator('[data-testid="files-tree-item"][data-path="b.txt"]').click();

    await expect(page.getByTestId('files-open-path')).toContainText('b.txt');
    await expect(followChip(page)).toBeVisible();
    await expect(dock(page)).toHaveAttribute('data-following-person-id', String(priya.id));
});

test('keeps following while the teammate moves from a file to the running app and back', async ({ yak, join, page }) => {
    const other = await priyaScrolledOnFile(yak, join);
    await face(page, priya.id).click();
    await expect(followChip(page)).toBeVisible();
    await expect(page.getByTestId('shared-file-view')).toBeVisible();

    await pickTarget(other.page, 'app');

    await expect(page.getByTestId('preview-path')).toBeAttached();
    await expect(page.getByTestId('shared-file-view')).toHaveCount(0);
    await expect(followChip(page)).toBeVisible();
    await expect(dock(page)).toHaveAttribute('data-following-person-id', String(priya.id));

    await pickTarget(other.page, `file:${yak.props.sharedFiles[0].id}`);

    await expect(page.getByTestId('shared-file-view')).toBeVisible();
    await expect(followChip(page)).toBeVisible();
});
