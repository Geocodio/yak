import { expect, test } from '../support/yak.ts';
import { fromApp, openEmbedThread, runInApp, sentToApp } from './helpers.ts';

test.beforeEach(async ({ page }) => runInApp(page));

test('shows the conversation and its cards without header, rail or composer', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await expect(page.getByTestId('thread-conversation')).toBeVisible();
    await expect(page.getByTestId('questions-form')).toBeVisible();
    await expect(page.getByTestId('embed-shell')).toBeVisible();

    for (const hidden of ['thread-header', 'thread-composer', 'thread-phone-tabs', 'thread-dock', 'thread-sidebar', 'app-shell', 'mobile-nav-toggle']) {
        await expect(page.getByTestId(hidden)).toHaveCount(0);
    }
});

test('shows the shared files and the walkthrough in the page', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await expect(page.getByTestId('thread-shared-files')).toContainText('research-report.html');
    await expect(page.getByTestId('thread-walkthrough')).toBeVisible();
    await expect(page.getByTestId('thread-composer')).toHaveCount(0);
});

test.describe('on a wide screen', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test('keeps the cards inline in the conversation', async ({ yak, page }) => {
        await openEmbedThread(yak, 'conversation');

        await expect(page.getByTestId('thread-conversation-scroller').getByTestId('questions-form')).toBeVisible();
        await expect(page.getByTestId('thread-sidebar')).toHaveCount(0);
        await expect(page.getByTestId('thread-composer')).toHaveCount(0);
    });
});

test('a normal session shows the full page and installs no receiver for the app', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await yak.open('thread/working');

    for (const shown of ['app-shell', 'thread-header', 'thread-composer', 'thread-sidebar']) {
        await expect(page.getByTestId(shown)).toBeVisible();
    }
    await expect(page.getByTestId('embed-shell')).toHaveCount(0);
    expect(await page.evaluate(() => typeof (window as unknown as { __yakEmbed?: unknown }).__yakEmbed)).toBe('undefined');
});

test('shows the time left of each awake sandbox in the waiting card', async ({ yak, page }) => {
    await openEmbedThread(yak, 'waiting');

    await page.getByTestId('waiting-capacity').getByText(/./).first().click();
    const details = page.getByTestId('waiting-slot-details');
    await expect(details).toContainText('Running a turn');
    await expect(details).toContainText('Paused, idle 3 minutes. Can be stopped in 7 minutes.');
    await expect(details).toContainText('Yours: Paused');
    await expect(page.locator('[data-testid="waiting-slots"] li[title]')).toHaveCount(0);
});

test('shows an agent card without a Stop button and opens its steps', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    const card = page.getByTestId('agent-card');
    await expect(card).toHaveAttribute('id', 'agent-aone');
    await expect(page.getByTestId('agent-stop')).toHaveCount(0);
    await expect(page.getByTestId('agent-card-body')).toHaveCount(0);

    await page.getByTestId('agent-card-toggle').click();
    await expect(page.getByTestId('agent-card-summary')).toContainText('Company pages are done.');
    await expect(page.getByTestId('agent-card-body')).toContainText('echo agent-step-one');
    await expect(page.getByTestId('agent-stop')).toHaveCount(0);
});

test('posts agents once on mount, and again when an agent starts after a refresh', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');

    await expect.poll(() => sentToApp(page, 'agents').then((all) => all.map(({ running, newest }) => ({ running, newest })))).toEqual([{ running: 0, newest: null }]);

    Object.assign(yak.props.agents.agents[0], { status: 'running', finishedAt: null });
    yak.props.agents.main.runningAgents = 1;
    await fromApp(page, { v: 1, type: 'refresh' });

    await expect.poll(() => sentToApp(page, 'agents').then((all) => all.map(({ running, newest }) => ({ running, newest })))).toEqual([{ running: 0, newest: null }, { running: 1, newest: 'agent-aone' }]);
    await expect(page.locator('[data-testid="agent-card"][data-status="running"]')).toBeVisible();
    await expect(page.getByTestId('agent-stop')).toHaveCount(0);
});

test('scrolls to the agent card that the agents message named when the app sends focus', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation');
    await expect.poll(() => sentToApp(page, 'agents')).toHaveLength(1);

    await fromApp(page, { v: 1, type: 'focus', fragment: 'agent-aone' });

    await expect(page.locator('#agent-aone')).toHaveAttribute('data-fragment-target', /.*/);
});

test('shows a message that was not sent with Retry and no Edit', async ({ yak, page }) => {
    await openEmbedThread(yak, 'conversation', (props) => {
        props.sendRun = { id: 7, kind: 'send_message', status: 'failed', message: 'Yak could not start the turn.', result: null, startedAt: '2026-12-15T10:00:00.000Z', finishedAt: null };
    });

    await expect(page.getByTestId('send-failure')).toContainText('Not sent to Yak');
    await expect(page.getByTestId('send-failure').getByRole('button', { name: 'Retry' })).toBeVisible();
    await expect(page.getByTestId('send-failure').getByRole('button', { name: 'Edit' })).toHaveCount(0);
});
