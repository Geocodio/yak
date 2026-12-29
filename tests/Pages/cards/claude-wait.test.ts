import { expect, test } from '../support/yak.ts';

const tryNow = '/threads/thread01/claude/try-now';

test('says why Yak waits and when it goes on, and tries again at once on Try now', async ({ yak, page }) => {
    await yak.open('thread/cards/claude-wait');
    const card = page.getByTestId('card-claude-wait');

    await expect(card).toContainText("Claude's API is overloaded. The problem is at Anthropic");
    await expect(page.getByTestId('claude-wait-next-step')).toContainText(/Yak tries again at .*34.*Nothing needed from you/);

    yak.answer('POST', tryNow, () => {
        yak.props.claudeWait = null;
    });
    await page.getByTestId('claude-wait-try').click();

    await expect(card).toHaveCount(0);
    expect(yak.sentTo('POST', tryNow)).toHaveLength(1);
});

test('says so when Try now fails, and lets the person press it again', async ({ yak, page }) => {
    await yak.open('thread/cards/claude-wait');
    yak.answer('POST', tryNow, { status: 500, json: {} });

    await page.getByTestId('claude-wait-try').click();

    await expect(page.getByTestId('claude-wait-error')).toHaveText('Yak could not try again. Press Try now once more.');
    await expect(page.getByTestId('claude-wait-try')).toBeEnabled();
});

test('stops the turn from the card', async ({ yak, page }) => {
    await yak.open('thread/cards/claude-wait');

    await page.getByTestId('claude-wait-stop').click();

    await yak.waitForSent('POST', '/threads/thread01/stop');
});

test('says that Yak tries again once the time has come', async ({ yak, page }) => {
    await yak.open('thread/cards/claude-wait');

    await page.clock.fastForward('04:01');

    await expect(page.getByTestId('claude-wait-next-step')).toHaveText('Yak is trying again now.');
    await expect(page.getByTestId('claude-wait-try')).toBeDisabled();
});

test('shows the tries of Claude Code live, and one quiet line once Claude is back', async ({ yak, page }) => {
    await yak.open('thread/cards/claude-wait', (props) => {
        props.claudeWait = null;
    });

    yak.append('entry', { role: 'system', subtype: 'api_retry', cause: 'overloaded', attempt: 4, maxRetries: 10 });
    await expect(page.getByTestId('thread-claude-retrying')).toContainText('Claude is overloaded. Trying again (4 of 10)');

    yak.append('claude.back', { cause: 'overloaded', seconds: 300 });
    yak.append('entry', { role: 'assistant', messageId: 'm9', blocks: [{ type: 'text', text: 'I go on.' }] });

    await expect(page.getByTestId('claude-back')).toContainText('Yak went on after a wait · Claude’s API was overloaded for 5 minutes.');
    await expect(page.getByTestId('thread-claude-retrying')).toHaveCount(0);
});
