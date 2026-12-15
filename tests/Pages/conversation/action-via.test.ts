import { expect, test } from '../support/yak.ts';

const ana = { id: 2, name: 'Ana Example', firstName: 'Ana', initials: 'AE', avatarUrl: null, colour: 1 };

test.describe('where an action came from', () => {
    test('shows a thread chip that links to the thread, a Claude Code chip, and no chip for a dashboard action', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('action', { kind: 'turn.stopped', actor: ana, forPerson: null, text: null, via: { source: 'thread', threadId: 'thread02', title: 'fix-login-bug' } });
        yak.append('action', { kind: 'review.requested', actor: ana, forPerson: null, text: null, via: { source: 'device' } });
        yak.append('action', { kind: 'plan.started', actor: ana, forPerson: null, text: null });

        yak.append('action', { kind: 'refresh.requested', actor: ana, forPerson: null, text: null, via: { source: 'thread' } });

        const rows = page.getByTestId('thread-action');
        await expect(rows).toHaveCount(4);
        await expect(rows.nth(0)).toContainText('Ana stopped Yak');
        await expect(rows.nth(0).getByTestId('action-via')).toHaveText('fix-login-bug');
        await expect(rows.nth(0).getByTestId('action-via')).toHaveAttribute('href', '/threads/thread02');
        await expect(rows.nth(1)).toContainText('Ana asked for a review');
        await expect(rows.nth(1).getByTestId('action-via')).toHaveText('Claude Code');
        await expect(rows.nth(3).getByTestId('action-via')).toHaveText('Private thread');
        await expect(rows.nth(3).locator('a')).toHaveCount(0);
        await expect(rows.nth(2).getByTestId('action-via')).toHaveCount(0);
    });
});
