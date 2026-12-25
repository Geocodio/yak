import { expect, test } from '../support/yak.ts';

const row = (name: string) => `[data-testid="shared-file-row"][data-file-name="${name}"]`;

test('shows the card with an action for each type of file', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files');
    // The board has its own card; the chart and the table sit together in a card of two files.
    const rowOf = (name: string) => page.locator(row(name)).first();

    await expect(page.getByText('2 shared files')).toBeVisible();
    await expect(rowOf('board.html')).toContainText('Open');
    await expect(rowOf('latency.png')).toContainText('View');
    await expect(rowOf('latency.png').getByTestId('shared-file-thumb')).toBeVisible();
    await expect(rowOf('results.csv')).toContainText('Download');
    await expect(page.getByTestId('thread-shared-files').getByTestId('shared-file-team-badge')).toHaveCount(0);
});

test('plays a video in place and keeps the download beside it', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => {
        const csv = props.sharedFiles.find((file) => file.name === 'results.csv')!;
        Object.assign(csv, { name: 'demo.mp4', kind: 'video' });
    });
    const video = page.locator(row('demo.mp4')).first();

    await expect(video.getByTestId('shared-file-download')).toHaveAttribute('download', 'demo.mp4');
    await video.getByTestId('shared-file-open').click();
    await expect(page.locator('video')).toBeVisible();
});

test('lists the files in the Overview rail, newest first, with the Team badge, and no versions for one person', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => {
        props.sharedFiles[0].sharedWithTeam = true;
        props.thread.sharedWorkStartedAt = null;
        props.sharedFiles[0].versions = [];
    });

    await expect(page.getByTestId('rail-shared-files-count')).toHaveText('3');
    await expect(page.getByTestId('rail-shared-file-name')).toHaveText(['results.csv', 'latency.png', 'board.html']);
    await expect(page.locator('[data-testid="rail-shared-file"][data-file-name="board.html"]').getByTestId('shared-file-team-badge')).toBeVisible();
    await expect(page.getByTestId('rail-shared-file-versions')).toHaveCount(0);
});

test('hides the rail section and the card when the thread has no shared files', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => void (props.sharedFiles = []));

    await expect(page.getByTestId('thread-composer-input')).toBeVisible();
    await expect(page.getByTestId('overview-shared-files')).toHaveCount(0);
    await expect(page.getByTestId('thread-shared-files')).toHaveCount(0);
});

test('shows who asked for each version and labels the one from before others joined', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files');

    await expect(page.getByTestId('thread-shared-files').getByTestId('shared-file-asked-by').first()).toContainText('asked by Jane');
    await expect(page.getByTestId('shared-file-update')).toContainText('asked by Priya');
    await expect(page.locator('[data-testid="rail-shared-file"][data-file-name="board.html"]').getByTestId('rail-shared-file-asked-by')).toContainText('Priya');
    const board = page.locator('[data-testid="rail-shared-file"][data-file-name="board.html"]');
    await expect(board.getByTestId('rail-shared-file-version')).toHaveText([/2/, /1/]);
    await expect(board.locator('[data-testid="rail-shared-file-version"][data-version="1"]')).toContainText('Before others joined');
});

test('lists files updated together in one row, and opens each from its name', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => {
        const { versions } = props.sharedFiles[0];
        props.sharedFiles[1].versions = versions;
        props.sharedFiles[2].versions = versions;
    });
    const update = page.getByTestId('shared-file-update');
    const file = (name: string) => update.locator(`[data-file-name="${name}"]`);

    await expect(update).toHaveCount(1);
    await expect(update).toContainText('Updated 3 files');
    await expect(page.locator(row('board.html'))).toHaveCount(1);
    await expect(file('board.html')).toContainText('v2');
    await expect(file('results.csv').getByRole('link', { name: /^Download\s*results\.csv/ })).toHaveAttribute('download', 'results.csv');

    await file('latency.png').getByRole('button').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await file('board.html').getByRole('button').click();
    await expect(page.getByTestId('shared-file-bar')).toBeVisible();
});

test('folds a long list of updated files behind Show more', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => {
        const [board] = props.sharedFiles;
        props.sharedFiles = Array.from({ length: 11 }, (_, index) => ({ ...board, id: `page${index}`, name: `page-${index}.html` }));
    });
    const files = page.getByTestId('shared-file-update-file');

    await expect(files).toHaveCount(8);
    await page.getByRole('button', { name: 'Show 3 more' }).click();
    await expect(files).toHaveCount(11);
    await page.getByRole('button', { name: 'Show fewer' }).click();
    await expect(files).toHaveCount(8);
});

test.describe('sharing a file with the team', () => {
    const share = async (yak: Parameters<Parameters<typeof test>[2]>[0]['yak'], page: Parameters<Parameters<typeof test>[2]>[0]['page']) => {
        yak.answer('PUT', '/threads/thread01/files/board01/team-share', () => void (yak.props.sharedFiles[0].sharedWithTeam = true));
        await page.locator(`${row('board.html')} [data-testid="shared-file-share"]`).first().click();
        await expect(page.getByTestId('shared-file-share-dialog')).toBeVisible();
        await page.getByTestId('shared-file-team-toggle').click();
    };

    test('asks before sharing a file of a private thread, and then marks it Team', async ({ yak, page }) => {
        await yak.open('thread/files/shared-files', (props) => ((props.thread.visibility = 'private'), (props.thread.isOwner = true)));
        await share(yak, page);

        await expect(page.getByTestId('shared-file-confirm')).toContainText('Share this file with the team?');
        await expect(page.getByTestId('shared-file-confirm')).toContainText('This thread is private.');
        await page.getByTestId('shared-file-confirm-share').click();

        expect((await yak.waitForSent('PUT', '/threads/thread01/files/board01/team-share')).body).toEqual({ shared: true });
        await expect(page.locator(row('board.html')).getByTestId('shared-file-team-badge').first()).toBeVisible();
    });

    test('shares nothing when the confirm is cancelled', async ({ yak, page }) => {
        await yak.open('thread/files/shared-files', (props) => ((props.thread.visibility = 'private'), (props.thread.isOwner = true)));
        await share(yak, page);

        await page.getByTestId('shared-file-confirm-cancel').click();

        await expect(page.getByTestId('shared-file-confirm')).toHaveCount(0);
        expect(yak.sentTo('PUT', /team-share/)).toEqual([]);
    });

    test('shares at once on a team thread, with no confirm', async ({ yak, page }) => {
        await yak.open('thread/files/shared-files');
        await share(yak, page);

        await expect(page.getByTestId('shared-file-share-dialog')).toContainText('Anyone signed in to Yak can open this file.');
        await expect(page.getByTestId('shared-file-confirm')).toHaveCount(0);
        expect((await yak.waitForSent('PUT', '/threads/thread01/files/board01/team-share')).body).toEqual({ shared: true });
    });
});

test('shows a page that a message writes as an image as a link, and an image as an image', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files');
    yak.append('entry', { role: 'assistant', messageId: 'm9', blocks: [{ type: 'text', text: 'Ready.', html: '<p>Ready. <img src="board.html" alt="Wait time board"> <img src="latency.png" alt="Latency chart"></p>' }] });

    const link = page.getByRole('link', { name: 'Wait time board' });
    await expect(link).toHaveAttribute('href', '/files/board01');
    await expect(link).toHaveAttribute('target', '_blank');
    await expect(page.getByRole('img', { name: 'Latency chart' })).toHaveAttribute('src', '/files/chart01');
});

test.describe('in the web view of the phone app', () => {
    test.use({ viewport: { width: 390, height: 800 }, isMobile: true, hasTouch: true });

    test('opens a new tab from the card, with no second button for it', async ({ yak, page }) => {
        await yak.open('thread/files/shared-files', (props) => void (props.embed = { bridge: 1 }));
        const open = page.locator(row('board.html')).getByTestId('shared-file-open').first();

        await expect(open).toBeVisible();
        await expect(open).toHaveAttribute('target', '_blank');
        await expect(page.getByTestId('shared-file-open-tab')).toHaveCount(0);
    });
});
