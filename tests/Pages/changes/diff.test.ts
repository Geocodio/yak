import { openFromMenu } from '../shell/helpers.ts';
import { expect, test } from '../support/yak.ts';

test.describe('a thread with a stored diff', () => {
    test.beforeEach(async ({ yak, page }) => {
        await yak.open('thread/changes/diff');
        await page.getByTestId('thread-dock-toggle-files').click();
        await expect(page.getByTestId('changes-summary')).toContainText('4 files changed');
    });

    test('counts the files on the Changes tab and opens a diff from the list', async ({ page }) => {
        await expect(page.getByTestId('thread-dock-count-files')).toHaveText('4');

        await page.getByTestId('changes-file-resources/js/board/DealCard.tsx').getByRole('button').first().click();

        await expect(page.getByTestId('changes-diff-viewer').filter({ hasText: 'toLocaleDateString' })).toBeVisible();
    });

    test('leads each file with a status tile, shows the viewed progress and takes the filter shortcut', async ({ page }) => {
        await expect(page.getByTestId('changes-file-app/Format.php').getByTestId('changes-status-tile')).toBeVisible();
        await expect(page.getByTestId('changes-viewed-progress')).toHaveText('0 of 4 viewed');
        await expect(page.getByTestId('changes-filter-hint')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Keyboard shortcuts' })).toBeVisible();

        await page.keyboard.press('/');

        await expect(page.getByLabel('Filter files')).toBeFocused();
    });

    test('draws every changed file as a card, with a renamed banner only where the old path is known', async ({ page }) => {
        await expect(page.getByTestId('changes-file-card')).toHaveCount(4);
        await expect(page.getByTestId('changes-renamed-banner')).toHaveCount(1);
        await expect(page.getByTestId('changes-renamed-banner')).toHaveText('Renamed from src/old-name.php');
        await expect(page.getByTestId('changes-pane')).not.toContainText('Renamed from null');
    });

    test('labels the stack select and counts the files of each sub-thread, leaving the count off when unknown', async ({ page }) => {
        await page.getByTestId('files-mode-changed').click();
        await expect(page.getByText('Showing')).toBeVisible();

        await page.getByTestId('changes-child-switch').click();

        await expect(page.getByRole('option', { name: 'This thread' })).toBeVisible();
        await expect(page.getByRole('option', { name: 'scout (3 files)' })).toBeVisible();
        await expect(page.getByRole('option', { name: 'builder', exact: true })).toBeVisible();
    });
});

test('counts the files again when a fresh diff is stored after the turn ended', async ({ yak, page }) => {
    await yak.open('thread/changes/diff');
    await expect(page.getByTestId('thread-dock-count-files')).toHaveText('4');

    yak.answers['/threads/thread01/diff'].diff.filesCount = 5;
    yak.append('diff.updated', {});

    await expect(page.getByTestId('thread-dock-count-files')).toHaveText('5');
});

test('says the diff is the last finished turn while a turn runs', async ({ yak, page }) => {
    await yak.open('thread/changes/diff');
    yak.answers['/threads/thread01/diff'].diff.isTurnRunning = true;

    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-working-note')).toBeVisible();
});

test('keeps the files of an earlier turn, with a line that the last changes are not saved', async ({ yak, page }) => {
    await yak.open('thread/changes/diff', (props) => {
        props.composer.savingSince = '2026-03-02T09:26:00Z';
    });
    const { diff } = yak.answers['/threads/thread01/diff'];
    diff.capturedAt = '2026-03-02T09:00:00Z';
    diff.isTurnRunning = true;

    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-saving-note')).toHaveText('Changes of the last turn not saved yet · 4m');
    await expect(page.getByTestId('changes-summary')).toBeVisible();
    await expect(page.getByTestId('changes-working-note')).toHaveCount(0);
});

test('says nothing about saving once the files of the last turn are there', async ({ yak, page }) => {
    await yak.open('thread/changes/diff', (props) => {
        props.composer.savingSince = '2026-03-02T09:26:00Z';
    });
    yak.answers['/threads/thread01/diff'].diff.capturedAt = '2026-03-02T09:26:03Z';

    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-summary')).toBeVisible();
    await expect(page.getByTestId('changes-saving-note')).toHaveCount(0);
});

test.describe('a thread without a diff', () => {
    test('shows the empty state', async ({ yak, page }) => {
        await yak.open('thread/changes/empty');
        await openFromMenu(page, 'files');
        await page.getByTestId('files-mode-changed').click();

        await expect(page.getByTestId('changes-empty')).toBeVisible();
        await expect(page.getByTestId('changes-working')).toHaveCount(0);
    });

    test('says Yak is working while the runner is busy', async ({ yak, page }) => {
        await yak.open('thread/changes/empty', (props) => {
            props.thread.runnerState = 'busy';
        });
        await openFromMenu(page, 'files');
        await page.getByTestId('files-mode-changed').click();

        await expect(page.getByTestId('changes-working')).toContainText('Yak is working');
        await expect(page.getByTestId('changes-empty')).toContainText('when this turn ends');
    });

    test('says the files of the last turn are being saved, and warns after a minute', async ({ yak, page }) => {
        await yak.open('thread/changes/empty', (props) => {
            props.composer.savingSince = '2026-03-02T09:29:54Z';
        });
        await openFromMenu(page, 'files');
        await page.getByTestId('files-mode-changed').click();

        await expect(page.getByTestId('changes-saving')).toContainText('The turn is done');
        await expect(page.getByTestId('changes-empty')).toHaveCount(0);

        await page.clock.fastForward(4 * 60_000);
        await expect(page.getByTestId('changes-saving')).toContainText('Not saved yet · 4m');
        await expect(page.getByTestId('changes-saving')).toContainText('The changes wait to be saved');
    });

    test('keeps the warning while a new turn runs', async ({ yak, page }) => {
        await yak.open('thread/changes/empty', (props) => {
            props.thread.runnerState = 'busy';
            props.composer.savingSince = '2026-03-02T09:20:00Z';
        });
        await openFromMenu(page, 'files');
        await page.getByTestId('files-mode-changed').click();

        await expect(page.getByTestId('changes-saving')).toContainText('The changes wait to be saved');
        await expect(page.getByTestId('changes-working')).toHaveCount(0);
    });

    test('has no tabs in the Overview rail and lists the Terminal row', async ({ yak, page }) => {
        await yak.open('thread/changes/empty');

        await expect(page.getByTestId('thread-sidebar')).toBeVisible();
        await expect(page.getByTestId('thread-sidebar').getByRole('tablist')).toHaveCount(0);

        await page.getByTestId('overview-fold-summary').click();

        await expect(page.getByTestId('environment-terminal')).toContainText('yak ssh thread01');
        await expect(page.getByTestId('environment-terminal')).toContainText('Set up SSH');
    });
});

test('writes large line counts in the header with thousands separators', async ({ yak, page }) => {
    await yak.open('thread/changes/child', (props) => {
        props.diffTotals = { additions: 15331, deletions: 1271, filesCount: 1200 };
    });

    await expect(page.getByTestId('thread-header-diff')).toContainText('+15,331');
    await expect(page.getByTestId('thread-header-diff')).toContainText('1,271');
});

test('shows the totals, the pull request and the brief of a sub-thread in its header', async ({ yak, page }) => {
    await yak.open('thread/changes/child');

    await expect(page.getByTestId('thread-header-diff')).toContainText('+7');
    await expect(page.getByTestId('thread-header-pr')).toContainText('#9');
    await expect(page.getByTestId('thread-breadcrumb-parent')).toContainText('Ship the importer');
    await expect(page.getByTestId('child-brief-toggle')).toContainText('Brief: Build the API client.');
    await expect(page.getByTestId('child-brief-body')).toHaveCount(0);

    await page.getByTestId('child-brief-toggle').click();

    await expect(page.getByTestId('child-brief-body')).toContainText('From Ship the importer');
    await expect(page.getByTestId('child-brief-body')).toContainText('Works on yak/imp/client');
});

test('offers no pull request for edits in a thread that only reads its repositories', async ({ yak, page }) => {
    await yak.open('thread/changes/diff', (props) => {
        props.thread.repo = 'workspace';
        props.thread.repositories = [{ repo: 'workspace', role: 'primary', setupStatus: 'ready' }, { repo: 'acme/app', role: 'context', setupStatus: 'ready' }];
    });
    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-review-bar')).toContainText('Check the result in the preview.');
    await expect(page.getByTestId('changes-review-bar').getByRole('button', { name: 'Open PR' })).toHaveCount(0);
});

test('the file tree and its filter stay in place while the view slides open', async ({ yak, page }) => {
    await yak.open('thread/shell-stack');
    await page.evaluate(() => {
        new MutationObserver((records) => {
            if (records.some((record) => [...record.removedNodes].some((node) => node instanceof Element && node.querySelector('[aria-label="Filter files"]') !== null))) {
                document.body.dataset.filterRemoved = 'true';
            }
        }).observe(document.body, { childList: true, subtree: true });
    });

    await page.getByTestId('thread-dock-toggle-files').click();
    await expect.poll(async () => (await page.getByTestId('changes-panel').boundingBox())?.width ?? 0).toBeGreaterThan(640);
    await page.getByTestId('thread-dock').evaluate((dock) => Promise.all(dock.getAnimations().map((animation) => animation.finished)));

    await expect(page.getByLabel('Filter files')).toBeVisible();
    await expect(page.locator('body')).not.toHaveAttribute('data-filter-removed');
});

test('the Overview stays at the right edge while a view slides open and shut', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1900, height: 900 });
    await yak.open('thread/shell-stack');
    const overview = page.getByTestId('thread-sidebar');
    const dock = page.getByTestId('thread-dock');
    await overview.evaluate((element) => {
        const places = new Set<number>();
        const record = () => {
            places.add(Math.round(element.getBoundingClientRect().left));
            document.body.dataset.overviewPlaces = [...places].join(' ');
            requestAnimationFrame(record);
        };
        record();
    });
    const place = String(Math.round((await overview.boundingBox())!.x));

    await page.getByTestId('thread-dock-toggle-preview').click();
    await expect(dock).toHaveAttribute('data-open', 'true');
    await dock.evaluate((element) => Promise.all(element.getAnimations().map((animation) => animation.finished)));
    await expect(page.locator('body')).toHaveAttribute('data-overview-places', place);

    await page.getByTestId('thread-dock-toggle-preview').click();
    await expect(dock).toHaveCount(0);
    await expect(page.locator('body')).toHaveAttribute('data-overview-places', place);
});
