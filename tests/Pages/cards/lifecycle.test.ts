import { expect, test } from '../support/yak.ts';

const run = (kind: string, status: 'pending' | 'done' | 'failed', extra: Record<string, unknown> = {}) => ({
    id: 21,
    kind,
    status,
    message: null,
    result: null,
    startedAt: '2026-03-02T09:30:01+00:00',
    finishedAt: status === 'pending' ? null : '2026-03-02T09:30:04+00:00',
    ...extra,
});

test.describe('closing and deleting a thread', () => {
    test('shows Closing while the job runs, and a failure with Retry', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'pending') };
        });
        await expect(page.getByTestId('thread-closing')).toContainText('Closing');

        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.close': run('thread.close', 'failed', { message: 'Yak could not close the thread. Try again in a moment.' }) };
        });
        await expect(page.getByTestId('job-failure')).toContainText('Could not close the thread');
        await expect(page.getByTestId('job-failure').getByRole('button', { name: 'Retry' })).toBeVisible();
    });

    test('shows Deleting while the job runs, and a failure with Retry', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.delete.thread01': run('thread.delete.thread01', 'pending') };
        });
        await expect(page.getByTestId('thread-deleting')).toContainText('Deleting');

        await yak.open('thread/cards/with-pull-request', (props) => {
            props.actionRuns = { 'thread.delete.thread01': run('thread.delete.thread01', 'failed', { message: 'The sandbox could not be destroyed yet. Try again in a moment.' }) };
        });
        await expect(page.getByTestId('job-failure')).toContainText('Could not delete the thread');
        await expect(page.getByTestId('job-failure')).toContainText('The sandbox could not be destroyed yet.');
    });
});
