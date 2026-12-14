import { expect, test } from '../support/yak.ts';

test.describe('a message that Claude has not read', () => {
    test('is greyed and says it is queued', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued');

        await expect(page.getByTestId('thread-message-pending')).toContainText('Not read yet');
        await expect(page.getByTestId('thread-queued')).toContainText('Queued. Yak picks this up next.');
    });

    test('turns into Claude thinking once it is read and before its first step', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued', (props) => {
            props.messages[0].state = 'read';
        });

        await expect(page.getByTestId('thread-thinking')).toContainText('Thinking…');
        await expect(page.getByTestId('thread-queued')).toHaveCount(0);
    });
});

test('a step group, a failed step and a lone command are drawn as rows of the conversation', async ({ yak, page }) => {
    await yak.open('thread/conversation/steps');

    await expect(page.getByTestId('thread-title')).toContainText('Fix the login redirect');
    await expect(page.getByTestId('thread-model-chip')).toContainText('Sonnet 5.5');

    const groups = page.getByTestId('step-group');
    await expect(groups).toHaveCount(2);
    await expect(groups.first()).toContainText('Ran 1 command, read 1 file');
    await expect(groups.first()).toContainText('1 failed');
    await expect(groups.nth(1)).toContainText('Ran 5 commands');
    await expect(page.getByText('Ran 5 commands')).toHaveCount(1);
    // The command after the reply is not folded into a group.
    await expect(page.locator('[data-testid=step-row]:not([data-testid=step-group] *)')).toHaveCount(1);

    await groups.first().locator('> summary').click();
    await groups.first().getByTestId('step-row').first().locator('> summary').click();
    await expect(page.getByTestId('step-detail').first()).toContainText('class LoginController');
});

test('the first message shows its picture, and the summary is formatted once', async ({ yak, page }) => {
    await yak.open('thread/conversation/picture');

    await expect(page.locator('[data-testid^=sent-attachment-]')).toHaveCount(1);
    await expect(page.getByTestId('thread-claude-message')).toHaveCount(1);
    await expect(page.getByTestId('thread-claude-message').getByRole('heading', { name: 'Summary' })).toBeVisible();
    await expect(page.getByTestId('thread-model-chip')).toContainText('Sonnet 5.5');
});

test('a thread of one person shows no marks of who it works for', async ({ yak, page }) => {
    await yak.open('thread/conversation/solo');

    await expect(page.getByTestId('run-footer')).toBeVisible();
    await expect(page.getByTestId('person-chip')).toHaveCount(0);
});

test.describe('a shared thread', () => {
    test('shows who Claude worked for, who steered, and marks every reply', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared');

        await expect(page.getByTestId('run-footer')).toBeVisible();
        await expect(page.getByTestId('run-footer').getByTestId('person-chip')).toHaveText([/for Sam/, /steered by Priya/]);

        const replies = page.getByTestId('thread-claude-message');
        await expect(replies).toHaveCount(2);

        for (const reply of await replies.all()) {
            await expect(reply.getByTestId('person-chip')).toContainText('for Sam');
        }
    });

    test('names the author of a message beside the picture', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared');

        await expect(page.getByTestId('thread-message').first()).toContainText('Sam Lee');
    });

    test('says in the rail who Yak is working for', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared-working');

        await expect(page.getByTestId('request-status')).toHaveText(/Working\s*·\s*for Sam/);
        await expect(page.getByTestId('request-status-person')).toContainText('for Sam');
    });

    test('says who stopped Claude, in the rail and on the run', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared-stopped');

        await expect(page.getByTestId('request-status')).toHaveText(/Stopped\s*·\s*by Priya/);
        await expect(page.getByTestId('run-footer').getByTestId('person-chip').filter({ hasText: 'stopped by Priya' })).toBeVisible();
    });
});

test('the phone Chat tab shows an activity dot only while Claude is busy', async ({ yak, page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await yak.open('thread/conversation/solo', (props) => {
        props.thread.runnerState = 'busy';
    });

    await expect(page.getByTestId('thread-phone-tab-chat-dot')).toBeVisible();
});

test('the phone Chat tab has no activity dot while Claude is idle', async ({ yak, page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await yak.open('thread/conversation/solo', (props) => {
        props.thread.runnerState = 'idle';
    });

    await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    await expect(page.getByTestId('thread-phone-tab-chat-dot')).toHaveCount(0);
});

test('a request that came by email reads as a note and a forwarded message', async ({ yak, page }) => {
    await yak.open('thread/conversation/email');

    await expect(page.getByTestId('email-request')).toContainText('Please look at this.');
    await expect(page.getByTestId('email-forwarded')).toContainText('Forwarded message');
    await expect(page.getByTestId('email-forwarded')).toContainText('Jane Cooper');
    await expect(page.getByTestId('email-forwarded')).toContainText('Second paragraph');
});

test('a thread that closed says why, and opens again', async ({ yak, page }) => {
    await yak.open('thread/conversation/closed');
    yak.answer('POST', '/threads/thread01/reopen', () => {
        yak.props.thread.status = 'open';
        yak.props.closedInfo = null;
    });

    await expect(page.getByText('Nobody used it for a while.')).toBeVisible();
    await expect(page.getByTestId('thread-follow-up')).toBeVisible();
    await page.getByTestId('thread-reopen').click();

    await expect(page.getByTestId('thread-closed-card')).toHaveCount(0);
});
