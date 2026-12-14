import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const openPanel = (page: Page) => page.getByTestId('thread-dock-toggle-agents').click();
const row = (page: Page, id: string) => page.locator(`[data-testid="agent-row"][data-agent-id="${id}"]`);

test.describe('the agents Claude called', () => {
    test('draw as a card that expands to its steps and opens the full log', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        const running = page.getByTestId('agent-card').filter({ hasText: 'Build company mockups' });

        await expect(running.getByTestId('agent-card-subtitle')).toContainText('general-purpose · background · Running');
        await expect(running.getByTestId('agent-card-subtitle')).toContainText('now: Write sales-pipeline.html');
        await expect(running.getByTestId('agent-stop')).toBeVisible();
        await expect(running.getByTestId('agent-card-body')).toHaveCount(0);

        await running.getByTestId('agent-card-toggle').click();

        await expect(running.getByTestId('agent-card-body')).toContainText('echo agent-step-one');
        await expect(running.getByTestId('agent-card-summary')).toContainText('Company pages are done.');
        await expect(running.getByTestId('agent-card-subtitle')).toContainText('41k tokens');

        await running.getByTestId('agent-card-full-log').click();

        await expect(page.getByTestId('transcript-overlay')).toContainText('echo agent-step-one');
    });

    test('keep a finished agent out of the reply and show no stop button', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        const finished = page.getByTestId('agent-card').filter({ hasText: 'Read the spec' });

        await expect(finished).toHaveAttribute('data-status', 'completed');
        await expect(finished.getByTestId('agent-card-subtitle')).toContainText('Finished after 9m 04s');
        await expect(finished.getByTestId('agent-stop')).toHaveCount(0);
    });

    test('draw a workflow as a card with its phases', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        const workflow = page.getByTestId('agent-card').filter({ hasText: 'Workflow: screenshot-review' });

        await expect(workflow.getByTestId('agent-card-subtitle')).toContainText('3 helpers');
        await expect(workflow.getByTestId('workflow-phases')).toContainText('Capture · done');
        await expect(workflow.getByTestId('workflow-phases')).toContainText('Review · 1 of 2 helpers');
        await expect(workflow.getByTestId('workflow-phases')).toContainText('Report · waiting');
    });

    test('include one that only the live feed knows, with its progress', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        const live = { ...yak.props.agents.agents[0], id: 'alive', toolUseId: 'toolu_live', description: 'Live only agent', parentTaskId: null, lastTool: 'Grep', status: 'running' };

        yak.append('agent.started', live);
        yak.append('agent.finished', { ...live, status: 'completed', finishedAt: '2026-03-02T09:31:00+00:00', durationMs: 62_000 });
        await openPanel(page);

        await expect(row(page, 'alive')).toContainText('Live only agent');
        await expect(row(page, 'alive')).toHaveAttribute('data-status', 'completed');
    });
});

test.describe('after helpers finished', () => {
    test('says which agent finished and that Yak continued, before the reply it started', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents-continued', (props) => {
            props.agents.agents[1].followUpTurnId = null;
        });

        await expect(page.getByTestId('agent-continued-row')).toContainText('Build company mockups finished after 9m 04s. Yak continued.');
        await expect(page.getByText('Both are in.')).toBeVisible();
    });

    test('names every agent a merged follow-up run took in, in finish order', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents-continued');

        await expect(page.getByTestId('agent-continued-row')).toHaveCount(1);
        await expect(page.getByTestId('agent-continued-row')).toContainText('Build company mockups and Review the mockups finished. Yak continued.');
    });
});

test.describe('the bar above the composer', () => {
    test('counts what is running and stops everything after an inline confirm', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        yak.answer('POST', '/threads/thread01/agents/stop', () => {});

        await expect(page.getByTestId('agents-bar-summary')).toContainText('2 helpers and 1 workflow running');
        await page.getByTestId('agents-stop-all').click();
        await expect(page.getByTestId('agents-stop-all-confirm')).toContainText('Stop all 3?');
        await page.getByTestId('agents-stop-all-cancel').click();

        await expect(page.getByTestId('agents-stop-all-confirm')).toHaveCount(0);
        await expect(page.getByTestId('agents-stop-all')).toBeVisible();
        expect(yak.sentTo('POST', '/threads/thread01/agents/stop')).toHaveLength(0);

        await page.getByTestId('agents-bar-view').click();
        await expect(page.getByTestId('agents-panel')).toBeVisible();
        await page.getByTestId('agents-bar').getByTestId('agents-stop-all').click();
        await page.getByTestId('agents-stop-all-confirmed').click();

        await yak.waitForSent('POST', '/threads/thread01/agents/stop');
        await expect(page.getByTestId('agents-stop-all-confirm')).toHaveCount(0);
    });
});

test.describe('the Helpers panel', () => {
    test('lists Yak and the nested helpers, and leaves the sub-threads to the board', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        await openPanel(page);

        await expect(page.getByTestId('agents-main-row')).toContainText('Yak (this thread)');
        await expect(page.getByTestId('agents-list')).toContainText('A helper that runs inside this thread. Same branch, same changes.');
        await expect(row(page, 'achild')).toContainText('started by Build company mockups');
        await expect(row(page, 'adone')).toContainText('finished');
        await expect(row(page, 'astopped')).toContainText('stopped');
        await expect(page.getByTestId('agents-list')).not.toContainText('Widgets design tokens');
        await expect(page.getByTestId('thread-board').getByTestId('board-row-toggle').first()).toBeAttached();
    });

    test('shows the selected agent with its stats, task and log, and stops it', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        yak.answer('POST', '/threads/thread01/agents/aone/stop', () => {
            yak.props.agents.agents[0].stopRequestedAt = '2026-03-02T09:31:00+00:00';
        });
        await openPanel(page);
        await row(page, 'aone').click();
        const detail = page.getByTestId('agent-detail');

        await expect(page.getByTestId('agent-detail-title')).toContainText('Build company mockups');
        await expect(detail).toContainText('41,210');
        await expect(page.getByTestId('agent-detail-task')).toContainText('Build the company list page.');
        await expect(detail).toContainText('echo agent-step-one');
        await expect(detail).toContainText('Company pages are done.');

        await detail.getByTestId('agent-stop').click();

        await yak.waitForSent('POST', '/threads/thread01/agents/aone/stop');
        await expect(detail.getByTestId('agent-stop')).toContainText('Stopping');
    });

    test('sends a message to an agent and says Claude has not passed it on yet', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        yak.answer('POST', '/threads/thread01/agents/aone/messages', { json: { id: 7, text: 'Use the compact table style', sentAt: '2026-03-02T09:31:00+00:00', forwardedAt: null } });
        await openPanel(page);
        await row(page, 'aone').click();
        await page.getByTestId('agent-message-input').fill('Use the compact table style');
        await page.getByTestId('agent-message-send').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/agents/aone/messages');
        expect(sent.body).toEqual({ message: 'Use the compact table style' });
        await expect(page.getByTestId('agent-message')).toContainText('Use the compact table style');
        await expect(page.getByTestId('agent-message')).toContainText('Waiting for Yak to pass it on');
        await expect(page.getByTestId('agent-message-input')).toHaveValue('');
    });

    test('shows why a message to an agent was not sent and keeps what was typed', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        yak.answer('POST', '/threads/thread01/agents/aone/messages', { status: 422, json: { message: 'This thread is closed.' } });
        await openPanel(page);
        await row(page, 'aone').click();
        await page.getByTestId('agent-message-input').fill('Hello there');
        await page.getByTestId('agent-message-send').click();

        await expect(page.getByTestId('agent-message-error')).toContainText('This thread is closed.');
        await expect(page.getByTestId('agent-message-input')).toHaveValue('Hello there');
        await expect(page.getByTestId('agent-message')).toHaveCount(0);
    });

    test('says that Claude passed a message on once it has', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents', (props) => {
            props.agents.agents[0].messages = [{ id: 3, text: 'Check the config', authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00', forwardedAt: '2026-03-02T09:30:30+00:00' }];
        });
        await openPanel(page);
        await row(page, 'aone').click();

        await expect(page.getByTestId('agent-message-passed')).toContainText('Yak passed it on');
    });

    test('tells a thread without agents that the helpers will show here', async ({ yak, page }) => {
        await yak.open('thread/working');

        await expect(page.getByTestId('agents-bar')).toHaveCount(0);
        await openPanel(page);
        await expect(page.getByTestId('agents-empty')).toContainText('No helpers yet. When Yak starts helpers, they show here.');
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('the Agents tab lists agents and a tap opens one with a way back', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');

        await expect(page.getByTestId('agents-bar-summary')).toContainText('2 helpers and 1 workflow running');
        await page.getByTestId('agents-bar-view').click();
        await expect(page.getByTestId('agents-panel')).toBeVisible();
        await expect(page.getByTestId('agent-detail')).toHaveCount(0);
        await row(page, 'aone').tap();
        await expect(page.getByTestId('agent-detail')).toBeVisible();
        await expect(page.locator('[data-testid="agents-list"]:visible')).toHaveCount(0);
        await page.getByTestId('agent-detail-back').tap();

        await expect(row(page, 'aone')).toBeVisible();
    });
});
