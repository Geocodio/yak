import type { Yak } from '../support/yak.ts';
import { openFromMenu } from '../shell/helpers.ts';
import { expect, test } from '../support/yak.ts';
import { boxOf } from './helpers.ts';

const file = 'app/Http/Controllers/Invitations/TeamInvitationController.php';

/** The sandbox answers what the saved page recorded: the tree for the Everything view, and the open file. */
function answerFiles(yak: Yak): void {
    yak.answer('GET', '/threads/thread01/files', () => ({ json: yak.answers['/threads/thread01/files?scope=repo&path='] }));
    yak.answer('GET', '/threads/thread01/files/content', () => ({ json: yak.answers[`/threads/thread01/files/content?scope=repo&path=${file}`] }));
}

test.describe('the thread page on a desktop', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('Files opens in Changed mode as a full-width view, the rail steps aside and Open PR stays in the header', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        await expect(page.getByTestId('thread-sidebar')).toBeVisible();
        await expect(page.getByTestId('thread-header-open-pr')).toBeVisible();
        await expect(page.getByTestId('environment-review-changes')).toHaveCount(0);
        await expect(page.getByTestId('thread-dock-toggle-changes')).toHaveCount(0);

        await page.getByTestId('thread-dock-toggle-files').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'changed');
        await expect(page.getByTestId('changes-panel')).toBeVisible();
        await expect(page.getByTestId('thread-header-open-pr')).toBeVisible();
        await expect(page.getByTestId('thread-dock-count-files')).toHaveText('1');
        await expect(page.getByTestId('files-mode-count')).toHaveText('1');
        await expect(page.getByTestId('changes-diff-split')).toBeAttached();

        await page.getByTestId('changes-mode-unified').click();
        await expect(page.getByTestId('changes-diff-split')).toHaveCount(0);
        await expect(page.getByTestId('changes-review-bar')).toBeAttached();

        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'false');
        expect((await boxOf(page.getByTestId('files-view'))).width).toBeGreaterThan(700);
    });

    test('the Overview rail opens and closes, and stays out of the tab order while closed', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const rail = page.getByTestId('thread-sidebar');
        expect(await rail.evaluate((element: HTMLElement) => element.inert)).toBe(false);
        const open = (await boxOf(rail)).width;
        expect(open).toBeGreaterThan(250);

        await page.getByTestId('thread-rail-toggle').click();
        await expect.poll(async () => (await boxOf(rail)).width).toBe(0);
        await expect.poll(() => rail.evaluate((element: HTMLElement) => element.inert)).toBe(true);
        await expect(rail).toHaveAttribute('aria-hidden', 'true');

        await page.getByTestId('thread-rail-toggle').click();
        await expect.poll(async () => (await boxOf(rail)).width).toBe(open);
        expect(await rail.evaluate((element: HTMLElement) => element.inert)).toBe(false);
    });

    test('the Overview rail has no transition when the visitor prefers reduced motion', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await yak.open('thread/phone/changes');
        await expect(page.getByTestId('thread-sidebar')).toHaveCSS('transition-property', 'none');
    });

    test('shows the preview link, which opens in a new tab', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const link = page.getByTestId('environment-preview-link');
        await expect(link).toHaveAttribute('href', 'https://widgets.yak.example.com');
        await expect(link).toHaveAttribute('target', '_blank');
        await expect(page.getByTestId('environment-preview-copy')).toBeAttached();
        await expect(page.getByTestId('environment-preview-open')).toHaveAttribute('target', '_blank');
    });

    test('folds the sandbox, account and run details by default', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        await expect(page.getByTestId('overview-fold')).toBeVisible();
        expect(await page.getByTestId('overview-fold').evaluate((element: HTMLDetailsElement) => element.open)).toBe(false);
        await expect(page.getByText('Sandbox and run details')).toBeVisible();
    });

    test('a thread on the computer has no Open PR button and says so in the sandbox line', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', (props) => {
            props.thread.ownerSide = 'device';
            props.composer.state = 'disabled_computer';
        });
        await expect(page.getByTestId('thread-sidebar')).toBeVisible();
        await expect(page.getByTestId('thread-header-open-pr')).toHaveCount(0);
        await page.getByTestId('overview-fold-summary').click();
        await expect(page.getByTestId('environment-sandbox-state')).toContainText('the Yak sandbox is not running it');
        await expect(page.getByTestId('environment-sandbox-state')).not.toContainText('awake and ready');
    });

    test('the header menu keeps only what has no other home, and the composer menu offers a sub-thread', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-copy-branch')).toBeVisible();
        await expect(page.getByTestId('thread-menu-close')).toBeVisible();
        await expect(page.getByTestId('thread-menu-delete')).toBeVisible();
        await expect(page.getByTestId('thread-menu-add-sub-thread')).toHaveCount(0);
        await expect(page.getByTestId('thread-menu-teleport')).toHaveText('Teleport to your computer');
        await expect(page.getByTestId('thread-menu-share')).toHaveCount(0);
        await page.keyboard.press('Escape');

        await page.getByTestId('composer-plus-menu').click();
        await page.getByTestId('composer-add-sub-thread').click();
        await expect(page.getByTestId('stack-add-dialog')).toBeVisible();
    });

    test('a changed file collapses, and its header opens the editor in Everything mode', async ({ yak, page }) => {
        answerFiles(yak);
        await yak.open('thread/phone/changes');
        await page.getByTestId('thread-dock-toggle-files').click();
        await expect(page.getByTestId('changes-diff-viewer')).toBeAttached();
        await page.getByTestId('changes-file-header').locator('button[aria-label="Collapse file"]').click();
        await expect(page.getByTestId('changes-diff-viewer')).toHaveCount(0);

        await page.getByTestId('changes-edit-file').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'everything');
        await expect(page.getByTestId('files-open-tabs')).toBeVisible();
        await expect(page.getByTestId('files-open-path')).toContainText('TeamInvitationController.php');
    });

    test('Everything shows the full tree with a changed badge, View diff returns to Changed, and Edit file comes back', async ({ yak, page }) => {
        answerFiles(yak);
        await yak.open('thread/phone/changes');
        await page.getByTestId('thread-dock-toggle-files').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'changed');

        await page.getByTestId('files-mode-everything').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'everything');
        await expect(page.locator('[data-path="other.txt"]')).toBeAttached();
        await expect(page.getByTestId(`file-changed-${file}`)).toBeAttached();

        await page.locator(`[data-path="${file}"]`).click();
        await page.getByTestId('files-view-diff').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'changed');
        await expect(page.getByTestId('changes-panel')).toBeVisible();

        await page.getByTestId('changes-edit-file').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'everything');
        await expect(page.getByTestId('files-open-path')).toContainText('TeamInvitationController.php');
        await page.getByTestId('files-mode-changed').click();
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'changed');
    });

    test('adds a tab per repository on the Everything view', async ({ yak, page }) => {
        answerFiles(yak);
        await yak.open('thread/phone/changes', undefined, '/threads/thread01#panel=files');
        await page.getByTestId('files-mode-everything').click();
        await expect(page.getByTestId('files-tab-acme/site')).toBeVisible();
        await expect(page.getByTestId('files-tab-acme/widgets')).toBeVisible();
        await page.getByTestId('files-tab-acme/site').click();
        await expect(page.getByTestId('files-tab-acme/site')).toHaveAttribute('aria-selected', 'true');

        // The arrow keys take the focus along, also when the panel loads the other repository.
        await page.getByTestId('files-tab-acme/site').press('ArrowRight');
        await expect(page.getByTestId('files-tab-acme/widgets')).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByTestId('files-tab-acme/widgets')).toBeFocused();
    });

    test('Files opens in Everything mode when the thread has no changes, and Changed says so', async ({ yak, page }) => {
        answerFiles(yak);
        const saved = yak.serve('thread/phone/changes', (props) => {
            props.diffTotals = null;
        });
        const diff = saved.answers?.['/threads/thread01/diff'];
        Object.assign(diff.diff, { files: [], filesCount: 0, additions: 0, deletions: 0 });
        await page.clock.install({ time: saved.savedAt });
        await page.goto(saved.url);

        await openFromMenu(page, 'files');
        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'everything');
        await expect(page.getByTestId('files-panel')).toBeVisible();
        await page.getByTestId('files-mode-changed').click();
        await expect(page.getByTestId('changes-empty')).toBeVisible();
    });

    test('an open panel stays in the address when a refresh that started before it ends', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        await expect(page.getByTestId('thread-dock-toggle-files')).toBeVisible();
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        let release = (): void => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        yak.answer('GET', '/threads/thread01', async () => {
            await held;
        });
        const before = yak.sentTo('GET', '/threads/thread01').length;
        await yak.announceChange();
        await yak.waitForSent('GET', '/threads/thread01', before + 1);

        await page.getByTestId('thread-dock-toggle-files').click();
        await expect.poll(() => page.evaluate(() => location.hash)).toBe('#panel=files');
        release();
        await expect(page.getByTestId('files-view')).toBeVisible();
        expect(await page.evaluate(() => location.hash)).toBe('#panel=files');
    });

    test('a changed file keeps its name where the panel is narrow', async ({ yak, page }) => {
        for (const width of [1024, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await yak.open('thread/phone/changes', undefined, '/threads/thread01#panel=files');
            const path = page.getByTestId('changes-file-header').locator('code');
            await expect(path).toBeVisible();
            const isTailShown = await path.evaluate((element) => {
                const text = document.createTreeWalker(element, NodeFilter.SHOW_TEXT).nextNode() as Text;
                const name = document.createRange();
                name.setStart(text, text.length - 14);
                name.setEnd(text, text.length);
                const [shown, box] = [name.getBoundingClientRect(), element.getBoundingClientRect()];

                return shown.left >= box.left && shown.right <= box.right + 1;
            });
            expect(isTailShown, `${width} px`).toBe(true);
            await expect(page.getByTestId('files-mode-everything')).toBeAttached();
        }
    });
});

test.describe('the thread page below 1200 px', () => {
    test.use({ viewport: { width: 1100, height: 800 } });

    test('the floating Overview rail slides in over the open view', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const rail = page.getByTestId('thread-sidebar');
        await page.getByTestId('thread-dock-toggle-files').click();
        await expect.poll(() => rail.evaluate((element: HTMLElement) => element.inert)).toBe(true);
        await expect(rail).toHaveCSS('opacity', '0');

        await page.getByTestId('thread-rail-toggle').click();
        await expect.poll(() => rail.evaluate((element: HTMLElement) => element.inert)).toBe(false);
        await expect(rail).toHaveCSS('position', 'absolute');
        await expect(rail).toHaveCSS('opacity', '1');
    });
});
