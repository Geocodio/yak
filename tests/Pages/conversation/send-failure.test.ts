import { expect, savedPage, test } from '../support/yak.ts';

// The page's clock starts at the moment the page was saved.
const pageNow = Date.parse(savedPage('thread/conversation/queued').savedAt);

const failedRun = (message: string) => ({
    id: 7,
    kind: 'send_message',
    status: 'failed' as const,
    message,
    result: null,
    startedAt: new Date(pageNow - 5000).toISOString(),
    finishedAt: null,
});

test.describe('a message that was not sent', () => {
    test('names the failure and retries the same message', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued', (props) => {
            props.sendRun = failedRun('Yak could not wake the sandbox for this thread.');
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
            props.sendRun = failedRun('Yak could not start the turn.');
        });
        yak.answer('POST', /\/messages\/discard$/, { json: { text: 'Cover the retry path' } });

        await page.getByTestId('send-failure').getByRole('button', { name: 'Edit' }).click();

        await expect(page.getByTestId('thread-composer-input')).toHaveValue('Cover the retry path');
    });
});
