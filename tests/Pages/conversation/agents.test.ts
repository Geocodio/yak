import type { Page } from 'playwright/test';
import { openFromMenu } from '../shell/helpers.ts';
import { expect, test, type Yak } from '../support/yak.ts';

const openPanel = (page: Page) => openFromMenu(page, 'agents');
/** The server adds an entry the agent wrote, as the live feed carries it. */
const writes = (yak: Yak, id: string, entry: object) => yak.append('entry', { agentId: id, ...entry });
const runsCommand = (id: string, command: string) => ({ role: 'assistant', messageId: `m-${id}`, blocks: [{ type: 'tool_use', id, name: 'Bash', input: { command } }] });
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

        await expect(workflow.getByTestId('agent-card-subtitle')).toContainText('3 subagents');
        await expect(workflow.getByTestId('workflow-phases')).toContainText('Capture · done');
        await expect(workflow.getByTestId('workflow-phases')).toContainText('Review · 1 of 2 subagents');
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

test.describe('after subagents finished', () => {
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

        await expect(page.getByTestId('agents-bar-summary')).toContainText('2 subagents and 1 workflow running');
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

test.describe('the Subagents panel', () => {
    test('lists Yak and the nested subagents, and leaves the sub-threads to the board', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        await openPanel(page);

        await expect(page.getByTestId('agents-main-row')).toContainText('Yak (this thread)');
        await expect(row(page, 'aone')).toContainText('Company pages are done.');
        await expect(row(page, 'adone')).toContainText('Finished after 9m 04s');
        await expect(row(page, 'astopped')).toContainText('Stopped after 4m 20s');
        await expect(page.getByTestId('agents-list')).not.toContainText('Widgets design tokens');
        await expect(page.getByTestId('thread-board').getByTestId('board-row-toggle').first()).toBeAttached();
    });

    test('says what a subagent is and what a sub-thread is', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        await openPanel(page);
        await page.getByTestId('subagent-explain').click();

        await expect(page.getByTestId('subagent-or-sub-thread')).toContainText('An extra pair of hands inside this thread.');
        await expect(page.getByTestId('subagent-or-sub-thread')).toContainText('A thread of its own under this one.');
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('subagent-or-sub-thread')).toHaveCount(0);
    });

    test('shows the selected subagent as a conversation, and stops it', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents', (props) => {
            props.agents.agents[0].prompt = '## Goal\n\nBuild the **company list** page.\n\n' + 'Every row shows the name, the owner and the last contact. '.repeat(12);
        });
        yak.answer('POST', '/threads/thread01/agents/aone/stop', () => {
            yak.props.agents.agents[0].stopRequestedAt = '2026-03-02T09:31:00+00:00';
        });
        await openPanel(page);
        await row(page, 'aone').click();
        const detail = page.getByTestId('agent-detail');
        const task = page.getByTestId('agent-detail-task');

        await expect(page.getByTestId('agent-detail-title')).toContainText('Build company mockups');
        await expect(detail).toContainText('23 steps · 41k tokens');
        await expect(task.getByRole('heading', { name: 'Goal' })).toBeVisible();
        await expect(task.locator('strong')).toHaveText('company list');
        await expect(task).not.toContainText('**');
        await expect(task).not.toContainText('last contact');
        await task.getByTestId('thread-reply-more').click();
        await expect(task).toContainText('last contact');

        await expect(detail.getByText('Company pages are done.')).toBeVisible();
        await detail.getByTestId('thread-steps-toggle').click();
        await expect(detail.getByTestId('thread-steps-body')).toContainText('echo agent-step-one');
        await detail.getByTestId('agent-full-log').click();
        await expect(page.getByTestId('transcript-overlay')).toContainText('echo agent-step-one');
        await page.keyboard.press('Escape');

        await detail.getByTestId('agent-stop').click();

        await yak.waitForSent('POST', '/threads/thread01/agents/aone/stop');
        await expect(detail.getByTestId('agent-stop')).toContainText('Stopping');
    });

    test('shows each step the moment it happens, and keeps the others’ steps out', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await openPanel(page);
        await row(page, 'aone').click();
        const line = page.getByTestId('agent-conversation').getByTestId('thread-steps-toggle');
        await expect(line).toContainText('1 step');

        writes(yak, 'aone', runsCommand('toolu_live', 'npm run build'));
        writes(yak, 'achild', runsCommand('toolu_other', 'echo not-mine'));

        await expect(line).toContainText('npm run build');
        await expect(line).toContainText('2 steps');
        await expect(page.getByTestId('agent-conversation')).not.toContainText('not-mine');

        writes(yak, 'aone', { role: 'assistant', messageId: 'm-end', blocks: [{ type: 'text', text: 'The build passes.', html: '<p>The build passes.</p>' }] });
        await expect(page.getByTestId('agent-conversation').getByText('The build passes.')).toBeVisible();
    });

    test('says it thinks while a new subagent has no steps yet', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');
        await openPanel(page);
        await row(page, 'achild').click();

        await expect(page.getByTestId('agent-conversation').getByTestId('thread-thinking')).toContainText('Thinking…');
    });

    test('says when the steps did not load, and loads them on Try again', async ({ yak, page }) => {
        let isDown = true;
        yak.answer('GET', '/threads/thread01/events', () => (isDown ? { status: 500, json: {} } : { json: yak.answers['/threads/thread01/events'] }));
        await yak.open('thread/conversation/agents');
        await openPanel(page);
        await row(page, 'aone').click();

        await expect(page.getByTestId('agent-conversation')).toHaveAttribute('data-status', 'loading');
        for (let attempt = 0; attempt < 5; attempt++) {
            await page.clock.runFor(2000);
        }
        await expect(page.getByTestId('agent-log-error')).toContainText('The steps of this subagent did not load. The subagent itself keeps working.');

        // The feed also polls by itself, so a server that is back before the click could take the button away.
        await page.getByTestId('agent-log-retry').click();
        isDown = false;
        await expect(page.getByTestId('agent-conversation').getByText('Company pages are done.')).toBeVisible();
    });

    for (const [status, ending, closed] of [
        ['failed', 'The runner stopped before this subagent reported back. What it changed is still in this thread.', 'has stopped working. Write to Yak in the thread to try again.'],
        ['stopped', 'This subagent was stopped. What it changed is still in this thread.', 'was stopped. Write to Yak in the thread to go on with its work.'],
    ] as const) {
        test(`says how a ${status} subagent ended and where to go on`, async ({ yak, page }) => {
            await yak.open('thread/conversation/agents', (props) => {
                Object.assign(props.agents.agents[0], { status, finishedAt: '2026-03-02T09:29:00+00:00', summary: 'The runner stopped before this subagent reported back.' });
                props.agents.agents[0].messages = [{ id: 3, text: 'Check the config', authorName: 'Jane Cooper', sentAt: '2026-03-02T09:28:00+00:00', forwardedAt: null }];
            });
            await openPanel(page);
            await row(page, 'aone').click();

            await expect(page.getByTestId('agent-ended')).toHaveText(ending);
            await expect(page.getByTestId('agent-message-closed')).toContainText(closed);
            await expect(page.getByTestId('agent-message')).toContainText('The subagent ended before Yak passed it on');
            await expect(page.getByTestId('agent-message-form')).toHaveCount(0);
        });
    }

    test('shows the report of a finished subagent that left no words of its own', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents', (props) => {
            props.agents.agents.find((agent) => agent.id === 'adone')!.summary = 'The spec has **three** parts.';
        });
        await openPanel(page);
        await row(page, 'adone').click();

        await expect(page.getByTestId('agent-conversation').locator('strong')).toHaveText('three');
    });

    test('shows a report once, also when a message Yak never passed on comes after it', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents', (props) => {
            Object.assign(props.agents.agents[0], { status: 'completed', finishedAt: '2026-03-02T09:30:30+00:00', summary: 'Company pages are done.' });
            props.agents.agents[0].messages = [{ id: 3, text: 'Check the config', authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00', forwardedAt: null }];
        });
        await openPanel(page);
        await row(page, 'aone').click();

        await expect(page.getByTestId('agent-message')).toContainText('The subagent ended before Yak passed it on');
        await expect(page.getByTestId('agent-conversation').getByText('Company pages are done.')).toHaveCount(1);
    });

    test('keeps the first task of a resumed subagent on top, with the time it was given', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents', (props) => {
            // Yak resumed it a day after its first steps.
            props.agents.agents[0].startedAt = '2026-03-03T14:15:00+00:00';
        });
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await openPanel(page);
        await row(page, 'aone').click();
        const conversation = page.getByTestId('agent-conversation');
        await expect(conversation.getByText('Company pages are done.')).toBeVisible();
        const times = conversation.locator('time');
        await expect(times.first()).toHaveAttribute('datetime', (await times.nth(1).getAttribute('datetime'))!);

        writes(yak, 'aone', { role: 'user', kind: 'steer', text: 'Also add a search field.' });

        await expect(page.getByTestId('agent-follow-up')).toContainText('Yak');
        await expect(page.getByTestId('agent-follow-up')).toContainText('Also add a search field.');
        await expect(page.getByTestId('agent-detail-task')).toContainText('Build the company list page.');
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

    test('brings your own message into view when you had scrolled up', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents', (props) => {
            props.agents.agents[0].prompt = 'Build the page.\n\n' + 'Every row shows the name of the company.\n\n'.repeat(60);
        });
        yak.answer('POST', '/threads/thread01/agents/aone/messages', { json: { id: 7, text: 'Use the compact table style', sentAt: '2026-03-02T09:31:00+00:00', forwardedAt: null } });
        await openPanel(page);
        await row(page, 'aone').click();
        await page.getByTestId('agent-detail-task').getByTestId('thread-reply-more').click();
        await page.getByTestId('agent-conversation').hover();
        await page.mouse.wheel(0, -200);
        await page.getByTestId('agent-message-input').fill('Use the compact table style');
        await page.getByTestId('agent-message-send').click();

        await expect(page.getByTestId('agent-message')).toBeInViewport();
        await expect(page.getByTestId('agent-jump-to-newest')).toHaveCount(0);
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

        await expect(page.getByTestId('agent-message')).toContainText('Yak passed it on');
    });

    test('tells a thread without subagents what they are', async ({ yak, page }) => {
        await yak.open('thread/working');

        await expect(page.getByTestId('agents-bar')).toHaveCount(0);
        await openPanel(page);
        await expect(page.getByTestId('agents-empty')).toContainText('No subagents yet');
        await expect(page.getByTestId('agents-empty').getByTestId('subagent-or-sub-thread')).toBeVisible();
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('the Agents tab lists agents and a tap opens one with a way back', async ({ yak, page }) => {
        await yak.open('thread/conversation/agents');

        await expect(page.getByTestId('agents-bar-summary')).toContainText('2 subagents and 1 workflow running');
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
