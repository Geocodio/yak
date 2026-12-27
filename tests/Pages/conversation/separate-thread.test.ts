import { expect, test } from '../support/yak.ts';

const thread = { id: 'thread02', title: 'Speed up the CSV export', repo: 'acme/docs', visibility: 'team', isWaitingForRepository: false };
const card = { key: '2', state: 'started', files: 0, missing: [], thread };

test.describe('a separate thread that Yak started', () => {
    test.beforeEach(async ({ yak }) => {
        await yak.open('thread/cards/stopped');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    });

    test('turns from starting to started in one card, with a link and the files that stayed behind', async ({ yak, page }) => {
        const row = page.getByTestId('separate-thread-card');

        yak.append('separate_thread', { ...card, state: 'starting', files: 2 });
        await expect(row).toContainText('Starting a separate thread');
        await expect(row.locator('a')).toHaveCount(0);

        yak.append('separate_thread', { ...card, files: 1, missing: ['sample.zip (over 25 MB)'] });
        await expect(row).toHaveCount(1);
        await expect(row).toContainText('Started a separate thread');
        await expect(row).toContainText('acme/docs');
        await expect(row).toContainText('1 file');
        await expect(row).toContainText('Nothing comes back here.');
        await expect(row.getByTestId('separate-thread-missing')).toContainText('sample.zip (over 25 MB)');
        await expect(row.getByTestId('separate-thread-open')).toHaveAttribute('href', '/threads/thread02');
    });

    test('says when the thread waits for its repository, and names nothing to who may not open it', async ({ yak, page }) => {
        yak.append('separate_thread', { ...card, thread: { ...thread, isWaitingForRepository: true } });
        yak.append('separate_thread', { ...card, key: '3', thread: null });

        const rows = page.getByTestId('separate-thread-card');
        await expect(rows.nth(0)).toContainText('Begins when the setup of acme/docs is done.');
        await expect(rows.nth(1)).toContainText('Private thread');
        await expect(rows.nth(1).locator('a')).toHaveCount(0);
    });
});

test('the first message says that Yak wrote it, and links to the thread it came from', async ({ yak, page }) => {
    await yak.open('thread/conversation/setup', (props) => {
        props.messages[0].startedFrom = { threadId: 'thread02', title: 'Fix the login bug' };
    });

    await expect(page.getByTestId('thread-message')).toContainText('Written by Yak for');
    await expect(page.getByTestId('thread-message-started-from').locator('a')).toHaveAttribute('href', '/threads/thread02');
});
