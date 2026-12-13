import { as, expect, priya, test } from './support/yak.ts';

test('shows a new answer as soon as the server sends it', async ({ yak, page }) => {
    await yak.open('thread/working');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

    yak.append('entry', { role: 'assistant', messageId: 'm2', blocks: [{ type: 'text', text: 'The test passes too.', html: '<p>The test passes too.</p>' }] });

    await expect(page.getByText('The test passes too.')).toBeVisible();
});

test('shows who else is in the thread', async ({ yak, page, join }) => {
    const other = await join();
    await yak.open('thread/working');
    await other.open('thread/working', as(priya));

    await expect(page.getByTestId('thread-presence')).toHaveAccessibleName('People here: Jane Cooper, Priya Shah');
});
