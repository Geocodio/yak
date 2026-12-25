import { expect, savedPage, test } from '../support/yak.ts';
import { flash } from '../settings/helpers.ts';
import { boxOf, phone } from './helpers.ts';

test.describe('a running thread on a phone', () => {
    test.use({ ...phone, viewport: { width: 375, height: 812 } });

    test('shows a toast at the top, clear of the composer', async ({ yak, page }) => {
        await yak.open('thread/questions/live', (props) => {
            props.question!.questions = [props.question!.questions[1]];
        });
        flash(yak, { success: 'Sent to Yak.' });
        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('questions-submit').click();
        const toast = page.getByLabel('Notifications').getByText('Sent to Yak.');
        await expect(toast).toBeVisible();

        const [note, composer] = [await boxOf(toast), await boxOf(page.getByTestId('thread-composer'))];
        expect(note.y + note.height).toBeLessThanOrEqual(composer.y);
        expect(note.y).toBeLessThan(120);
    });

    test('lays out as tabs, with the overview behind its own tab', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
        await expect(page.getByTestId('thread-conversation-scroller')).toBeVisible();
        await expect(page.getByTestId('thread-composer')).toBeVisible();
        await expect(page.getByTestId('thread-sidebar')).toBeHidden();
        await expect(page.locator('[data-testid="thread-steps"][data-live="true"]')).toHaveCount(1);
        expect(await page.evaluate(() => window.innerWidth)).toBe(375);

        await page.getByTestId('thread-phone-tab-overview').click();
        await expect(page.getByTestId('thread-sidebar')).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('opens the steps of a long run without leaving the conversation', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        await expect(page.getByTestId('thread-steps-toggle')).toContainText('echo 120');
        await page.getByTestId('thread-steps-toggle').click();
        await expect(page.getByTestId('thread-steps-body')).toContainText('echo 77');
        await expect.poll(() => page.getByTestId('step-row').count()).toBeGreaterThan(100);
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('shows the six tabs and none of them scrolls the page sideways, Files in Changed mode first', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        await expect(page.getByTestId('thread-phone-tab-overview')).toBeVisible();
        const tabs = page.locator('[data-testid^="thread-phone-tab-"]:not([data-testid$="dot"]):not([data-testid$="count"])');
        await expect(tabs).toHaveText(['Chat', 'Overview', 'Preview', 'Files1', 'Terminal', 'Subagents']);

        for (const tab of ['files', 'terminal', 'agents', 'overview', 'preview', 'chat']) {
            await page.getByTestId(`thread-phone-tab-${tab}`).click();
            await expect(page.getByTestId(`thread-phone-tab-${tab}`)).toHaveAttribute('aria-selected', 'true');
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), { message: `${tab} scrolls sideways` }).toBe(true);
        }

        await page.getByTestId('thread-phone-tab-files').click();
        await expect(page.getByTestId('files-mode-switch')).toBeVisible();
        await expect(page.getByTestId('changes-panel')).toBeVisible();
        await expect(page.getByTestId('changes-diff-split')).toHaveCount(0);
        await expect(page.getByTestId('open-pull-request')).toBeVisible();
        await page.getByTestId('files-mode-everything').click();
        await expect(page.getByTestId('files-panel')).toBeVisible();
        await page.getByTestId('files-mode-changed').click();
        await expect(page.getByTestId('changes-panel')).toBeVisible();
        await page.getByTestId('thread-phone-tab-overview').click();
        await expect(page.getByTestId('thread-sidebar')).toBeVisible();
    });
});

test.describe('a running thread on an unfolded phone', () => {
    test.use({ viewport: { width: 712, height: 1000 }, isMobile: true, hasTouch: true });

    test('rests the composer on one line, opens it on a tap of the field and closes it on a tap outside', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        const composer = page.getByTestId('thread-composer');
        await expect(composer).toHaveAttribute('data-collapsed', 'true');
        await expect(page.getByTestId('thread-send')).toBeHidden();
        await expect(page.getByTestId('thread-stop')).toBeVisible();
        await expect(page.getByTestId('mobile-tab-bar')).toBeHidden();
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();

        await page.getByTestId('thread-composer-input').tap();
        await expect(composer).toHaveAttribute('data-collapsed', 'false');
        await expect(page.getByTestId('thread-send')).toBeVisible();
        await expect(page.getByTestId('thread-phone-tabs')).toBeHidden();

        await page.getByTestId('thread-conversation-scroller').tap({ position: { x: 20, y: 20 } });
        await expect(composer).toHaveAttribute('data-collapsed', 'true');
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    });

    test('brings the tabs back when the thread closes while the field has the focus', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        await page.getByTestId('thread-composer-input').tap();
        await expect(page.getByTestId('thread-phone-tabs')).toBeHidden();

        yak.props.thread.status = 'closed';
        yak.props.closedInfo = { reason: 'Nobody used it for a while.', closedAt: '2026-03-02T09:30:00+00:00', canReopen: true, openPullRequests: 0, replyUntil: null };
        yak.append('thread', { status: 'closed', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'closed' });

        await expect(page.getByTestId('thread-composer')).toHaveCount(0);
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    });

    test('brings the tabs back when the thread moves to a computer while the field has the focus', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        await page.getByTestId('thread-composer-input').tap();
        await expect(page.getByTestId('thread-phone-tabs')).toBeHidden();

        yak.props.teleport = savedPage('thread/cards/teleport-on-computer').props.teleport;
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'moved' });

        await expect(page.getByTestId('teleport-card')).toBeVisible();
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    });
});

test.describe('a running thread on a short desktop', () => {
    test.use({ viewport: { width: 1280, height: 600 } });

    test('keeps the conversation out from under the side panel', async ({ yak, page }) => {
        await yak.open('thread/phone/running');
        const message = page.getByTestId('thread-claude-message').last();
        await expect(message).toBeVisible();
        const [text, aside] = [await boxOf(message), await boxOf(page.getByTestId('thread-sidebar'))];
        expect(text.x + text.width).toBeLessThanOrEqual(aside.x + 0.5);
    });

    test('beside an open panel the message bar drops what has no room, and Stop covers nothing', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('thread/phone/running', undefined, '/threads/thread01#panel=files');
        await expect(page.getByTestId('thread-stop')).toBeVisible();
        await expect(page.getByTestId('composer-context')).toBeVisible();
        const stop = await boxOf(page.getByTestId('thread-stop'));
        const bar = await boxOf(page.getByTestId('thread-composer-tools'));
        const shown = (await Promise.all((await page.getByTestId('thread-composer-tools').locator('> *').all()).map((tool) => tool.boundingBox()))).filter((box) => box !== null && box.width > 0 && box.y < bar.y + bar.height);
        expect(shown.length).toBeGreaterThanOrEqual(2);
        for (const box of shown) {
            expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(stop.x);
        }
        await expect(page.getByTestId('thread-composer-hint')).toBeHidden();
    });
});
