import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { expectTouchTarget, phone } from '../phone/helpers.ts';

const removeUrl = /^\/threads\/thread01\/allowances\/[^/]+$/;
const rail = (page: Page) => page.getByTestId('overview-allowed');

/** The server takes the allowance back and sends the person's message, as the real one does. */
function answerRemoval(yak: Yak, status = 204, held: Promise<void> = Promise.resolve()): void {
    yak.answer('DELETE', removeUrl, async (sent) => {
        await held;

        if (status !== 204) {
            return { status, json: { message: 'Server Error' } };
        }

        const id = sent.path.split('/').at(-1);
        const allowance = yak.props.allowances.find((candidate: { id: string }) => candidate.id === id);
        yak.props.allowances = yak.props.allowances.filter((candidate: { id: string }) => candidate.id !== id);
        const template = yak.props.messages.find((message: { intent: string | null }) => message.intent === 'held_step');
        const text = `You may no longer ${allowance.scope}.`;
        yak.props.messages.push({ ...template, id: `turn-message-removed-${id}`, uuid: `removed-${id}`, text, bodyHtml: `<p>${text}</p>`, intent: 'allowed_list', author: yak.props.allowances[0]?.by ?? template.author, state: 'pending', readAfterSequence: null, sentAt: '2026-03-02T09:48:00+00:00' });

        return { status: 204, body: '' };
    });
}

test.describe('the allowed list on a wide screen', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('the rail lists each statement with who allowed it, and the menu counts them', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances');

        await expect(rail(page).getByRole('heading')).toHaveText('Allowed in this thread2');
        await expect(rail(page).getByTestId('allowance-scope')).toHaveText(['Push to yak/fix-ci', 'Comment on pull requests in acme/storefront']);
        await expect(rail(page).getByTestId('allowance').first()).toContainText('Sam · ');
        await expect(rail(page).getByRole('button', { name: 'Remove: Push to yak/fix-ci' })).toBeVisible();

        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-allowed')).toContainText('Allowed in this thread');
        await expect(page.getByTestId('thread-menu-allowed-count')).toHaveText('2');
    });

    test('removing a statement posts the removal, folds its row, lowers both counts and shows the message', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances');
        const id = yak.props.allowances[1].id as string;
        let release: () => void = () => {};
        const answered = new Promise<void>((resolve) => {
            release = resolve;
        });
        answerRemoval(yak, 204, answered);

        const remove = rail(page).getByRole('button', { name: 'Remove: Comment on pull requests in acme/storefront' });
        await remove.click();

        expect((await yak.waitForSent('DELETE', removeUrl)).path).toBe(`/threads/thread01/allowances/${id}`);
        await expect(remove).toBeDisabled();
        await expect(remove).toHaveAttribute('aria-busy', 'true');
        release();

        await expect(rail(page).getByTestId('allowance')).toHaveCount(1);
        await expect(rail(page).getByTestId('allowed-count')).toHaveText('1');
        await expect(rail(page).getByRole('status')).toHaveText('Removed: Comment on pull requests in acme/storefront');
        await expect(page.getByText('You may no longer comment on pull requests in acme/storefront.')).toBeVisible();
        await expect(page.getByTestId('thread-message-hold-marker').last()).toHaveText('From allowed list');

        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-allowed-count')).toHaveText('1');
    });

    test('an empty list reads None, with no count', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances', (props) => {
            props.allowances = props.allowances.slice(0, 1);
        });
        answerRemoval(yak);

        await rail(page).getByTestId('allowance-remove').click();

        await expect(rail(page).getByTestId('allowed-none')).toHaveText('None');
        await expect(rail(page).getByTestId('allowed-count')).toHaveCount(0);
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-allowed')).toHaveText('Allowed in this thread');
    });

    test('a removal that fails keeps the row and lets the person try again', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances');
        answerRemoval(yak, 500);

        await rail(page).getByTestId('allowance-remove').first().click();

        await expect(page.getByLabel('Notifications').getByText("Couldn't remove")).toBeVisible();
        await expect(rail(page).getByTestId('allowance')).toHaveCount(2);
        await expect(rail(page).getByTestId('allowance-remove').first()).toBeEnabled();
    });

    test('someone who may not answer held steps sees the list without a way to remove', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances', (props) => {
            props.allowances.forEach((allowance) => {
                allowance.canRemove = false;
            });
        });

        await expect(rail(page).getByTestId('allowance')).toHaveCount(2);
        await expect(rail(page).getByTestId('allowance-remove')).toHaveCount(0);
    });

    test('the menu item opens the rail and puts the focus on the list', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances');
        await page.getByTestId('thread-rail-toggle').click();
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'false');

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-allowed').click();

        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'true');
        await expect(rail(page).getByRole('heading')).toBeFocused();
    });

    test('a thread that never held a step has no list and no menu item', async ({ yak, page }) => {
        await yak.open('thread/working');

        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-rename')).toBeVisible();
        await expect(page.getByTestId('thread-menu-allowed')).toHaveCount(0);
        await expect(rail(page)).toHaveCount(0);
    });

    test('a new session shows its divider and the statements it ended, open', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances-ended');

        await expect(page.getByTestId('new-session-divider')).toContainText('New session · ');
        const ended = page.getByTestId('allowances-ended');
        await expect(ended.getByTestId('allowances-ended-summary')).toHaveText('2 allowed statements ended');
        await expect(ended.getByTestId('allowances-ended-list').locator('q')).toHaveText(['Push to yak/fix-ci', 'Comment on pull requests in acme/storefront']);
        await expect(rail(page).getByTestId('allowed-none')).toHaveText('None');

        await ended.getByTestId('allowances-ended-summary').click();
        await expect(ended.getByTestId('allowances-ended-list')).toBeHidden();
    });

    test('a new session that starts while the page is open shows its row', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        const ids = yak.props.allowances.map((allowance: { id: string }) => allowance.id);
        yak.props.endedAllowances = yak.props.allowances.map(({ id, scope, by }: { id: string; scope: string; by: unknown }) => ({ id, scope, by }));
        yak.props.allowances = [];

        yak.append('allowances.ended', { count: 2, ids });

        await expect(page.getByTestId('allowances-ended-summary')).toHaveText('2 allowed statements ended');
        await expect(page.getByTestId('allowances-ended-list').getByRole('listitem')).toHaveCount(2);
        await expect(rail(page).getByTestId('allowed-none')).toHaveText('None');
    });

    test('the thread list shows a held step under Needs you with its dot', async ({ yak, page }) => {
        await yak.open('thread/conversation/held-step');

        const group = page.getByTestId('thread-group-needs-you');
        await expect(group).toContainText('Step held · Push branch yak/fix-ci');
        await expect(group.getByTestId('thread-row-thread01').getByRole('img', { name: 'Needs you', exact: true })).toBeVisible();
        await expect(page.getByTestId('thread-state-line-thread01')).toHaveClass(/text-accent-text/);
    });
});

test.describe('the allowed list on a phone', () => {
    test.use(phone);

    test('the header menu opens the list as a sheet, with rows a finger can remove', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances');
        answerRemoval(yak);

        await page.getByTestId('thread-menu').tap();
        await page.getByTestId('thread-menu-allowed').tap();

        const sheet = page.getByTestId('allowed-sheet');
        await expect(sheet.getByRole('heading', { level: 3 })).toHaveText('Allowed in this thread2');
        await expectTouchTarget(sheet.getByTestId('allowance-remove'));
        await sheet.getByRole('button', { name: 'Remove: Push to yak/fix-ci' }).tap();
        await expect(sheet.getByTestId('allowance')).toHaveCount(1);
        await expect(sheet.getByTestId('allowed-count')).toHaveText('1');
    });

    test('the statements a new session ended start folded', async ({ yak, page }) => {
        await yak.open('thread/conversation/allowances-ended');

        const ended = page.getByTestId('allowances-ended');
        await expect(ended.getByTestId('allowances-ended-summary')).toHaveText('2 allowed statements ended');
        await expect(ended.getByTestId('allowances-ended-list')).toBeHidden();
        await expectTouchTarget(ended.getByTestId('allowances-ended-summary'));

        await ended.getByTestId('allowances-ended-summary').tap();
        await expect(ended.getByTestId('allowances-ended-list')).toBeVisible();
    });
});
