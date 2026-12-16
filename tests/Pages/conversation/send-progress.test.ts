import { expect, savedPage, test } from '../support/yak.ts';

// The page's clock starts at the moment the page was saved.
const pageNow = Date.parse(savedPage('thread/conversation/queued').savedAt);

const run = (change: { status: 'pending' | 'failed'; message: string | null; secondsAgo: number }) => ({
    id: 7,
    kind: 'send_message',
    status: change.status,
    message: change.message,
    result: null,
    startedAt: new Date(pageNow - change.secondsAgo * 1000).toISOString(),
    finishedAt: null,
});

test.describe('a message that Yak is still preparing', () => {
    test('shows the step it has reached', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued', (props) => {
            props.sendRun = run({ status: 'pending', message: 'Preparing GitHub access', secondsAgo: 2 });
        });

        const steps = page.getByTestId('send-progress');
        await expect(steps).toContainText('Waking the sandbox');
        await expect(steps).toContainText('Preparing GitHub access');
        await expect(steps).toContainText('Starting the turn');
        await expect(steps).not.toContainText('Still working');
        // The step list is the only thing that says what happens to the message.
        await expect(page.locator('[data-testid="thread-queued"], [data-testid="thread-waking"], [data-testid="thread-thinking"]')).toHaveCount(0);
    });

    test('says Still working after 20 seconds', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued', (props) => {
            props.sendRun = run({ status: 'pending', message: 'Waking the sandbox', secondsAgo: 25 });
        });

        await expect(page.getByTestId('send-progress')).toContainText('Still working');
    });

    test('is not shown when the page has no send run', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued');

        await expect(page.getByTestId('send-progress')).toHaveCount(0);
        await expect(page.getByTestId('send-failure')).toHaveCount(0);
    });
});

test.describe('a message that was not sent', () => {
    test('names the failure and retries the same message', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued', (props) => {
            props.sendRun = run({ status: 'failed', message: 'Yak could not wake the sandbox for this thread.', secondsAgo: 5 });
        });
        yak.answer('POST', /\/messages\/retry$/, { json: { status: 'retrying' } });

        await expect(page.getByTestId('send-failure')).toContainText('Not sent to Yak');
        await expect(page.getByTestId('send-failure')).toContainText('Yak could not wake the sandbox for this thread.');
        await expect(page.getByTestId('thread-queued')).toHaveCount(0);

        await page.getByTestId('send-failure').getByRole('button', { name: 'Retry' }).click();

        await yak.waitForSent('POST', /\/messages\/retry$/);
    });

    test('puts the text back in the composer on Edit', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued', (props) => {
            props.sendRun = run({ status: 'failed', message: 'Yak could not start the turn.', secondsAgo: 5 });
        });
        yak.answer('POST', /\/messages\/discard$/, { json: { text: 'Cover the retry path' } });

        await page.getByTestId('send-failure').getByRole('button', { name: 'Edit' }).click();

        await expect(page.getByTestId('thread-composer-input')).toHaveValue('Cover the retry path');
    });
});
