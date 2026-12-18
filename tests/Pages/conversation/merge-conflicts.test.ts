import { expect, test } from '../support/yak.ts';

test.describe('merge conflicts of the pull request', () => {
    test('are offered as a fix when nobody works on them, and asking shows that Yak is on it', async ({ yak, page }) => {
        await yak.open('thread/conversation/conflicts');
        await expect(page.getByTestId('milestone-conflicts')).toHaveText('Conflicts with main');
        await expect(page.getByTestId('thread-conflict-bar')).toContainText('Conflicts with main');
        yak.answer('POST', '/threads/thread01/pull-requests/*/fix', () => {
            yak.props.composer.conflicts = { ...yak.props.composer.conflicts, state: 'waiting', canFix: false };

            return { status: 202, json: { ok: true } };
        });

        await page.getByTestId('thread-conflict-fix').click();

        await expect(page.getByTestId('thread-working-bar')).toHaveText('Fixing merge conflicts');
        await expect(page.getByTestId('thread-conflict-bar')).toHaveCount(0);
    });

    test('show the push after the reply, and then what it reached', async ({ yak, page }) => {
        await yak.open('thread/conversation/conflicts-pushing');
        await expect(page.getByTestId('thread-action')).toContainText('Jane asked Yak to fix the merge conflicts');
        await expect(page.getByTestId('milestone-pushing')).toHaveText('Pushing to #214');
        await expect(page.getByTestId('thread-working-bar')).toHaveText(/^Pushing · \d+s$/);

        await yak.open('thread/conversation/conflicts-resolved');
        await expect(page.getByTestId('milestone-conflicts_resolved')).toHaveText('Conflicts resolved');
        await expect(page.getByTestId('milestone-pushed').last()).toHaveText('Pushed a41c9e2');
        await expect(page.getByTestId('milestone-checks_running')).toHaveText('Checks running');
        await expect(page.getByTestId('thread-working-bar')).toHaveCount(0);
    });

    test('are named as the next work while another turn runs', async ({ yak, page }) => {
        await yak.open('thread/composer/running', (props) => {
            props.queuedMessages = [];
            props.composer.conflicts = { rowId: 1, number: 214, base: 'main', state: 'waiting', since: null, canFix: false };
        });

        await expect(page.getByTestId('thread-working-bar')).toHaveText(/^Yak is working · 19m \d{2}s · merge conflicts next$/);
    });

    test('leave a line when Yak finds them, and when none are left', async ({ yak, page }) => {
        await yak.open('thread/conversation/conflicts');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        const actor = { id: null, name: 'Yak', firstName: 'Yak', initials: 'Y', avatarUrl: null, colour: null };

        yak.append('action', { kind: 'conflicts.found', actor, forPerson: null, text: 'main' });
        yak.append('action', { kind: 'conflicts.none_left', actor, forPerson: null, text: 'main' });

        await expect(page.getByTestId('thread-action').nth(0)).toContainText('Yak found merge conflicts with main');
        await expect(page.getByTestId('thread-action').nth(1)).toContainText('No conflicts left with main');
    });
});
