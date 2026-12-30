import assert from 'node:assert/strict';
import { test } from 'node:test';
import { needsAgentsReport, agentCardId, agentsForApp, agentsTabCount, buildTree, cardSubtitle, continuedByRun, countRunning, detailLine, flattenTree, formatAgentDuration, formatTokens, matchChild, mergeAgents, nowLabel, rowSubtitle, runningSummary, workflowPhases } from './agentsState.ts';

const agent = (id, extra = {}) => ({
    id, kind: 'agent', parentTaskId: null, toolUseId: null, depth: 1, agentType: 'general-purpose', description: id, workflowName: null, model: null, isBackground: true, status: 'running',
    lastTool: null, lastToolTarget: null, prompt: null, summary: null, totalTokens: 0, toolUses: 0, durationMs: 0, startedAt: null, finishedAt: null, stopRequestedAt: null, stopError: null, workflowProgress: null,
    startedByTurnId: null, followUpTurnId: null, messages: [], ...extra,
});

test('the running summary pluralizes agents and workflows', () => {
    assert.equal(runningSummary({ agents: 2, workflows: 1 }), '2 subagents and 1 workflow running');
    assert.equal(runningSummary({ agents: 1, workflows: 0 }), '1 subagent running');
    assert.equal(runningSummary({ agents: 0, workflows: 3 }), '3 workflows running');
    assert.equal(runningSummary({ agents: 1, workflows: 2 }), '1 subagent and 2 workflows running');
    assert.equal(runningSummary({ agents: 0, workflows: 0 }), null);
});

test('only running rows are counted, per kind', () => {
    const rows = [agent('a'), agent('b', { status: 'completed' }), agent('w', { kind: 'workflow' }), agent('c', { status: 'stopped' })];

    assert.deepEqual(countRunning(rows), { agents: 1, workflows: 1 });
});

test('the tree nests by parent and puts running agents first', () => {
    const rows = [agent('done', { status: 'completed' }), agent('parent'), agent('child', { parentTaskId: 'parent' }), agent('orphan', { parentTaskId: 'gone', status: 'failed' })];
    const flat = flattenTree(buildTree(rows));

    assert.deepEqual(flat.map((row) => [row.agent.id, row.depth, row.parent?.id ?? null]), [['parent', 0, null], ['child', 1, 'parent'], ['done', 0, null], ['orphan', 0, null]]);
});

test('live rows win over loaded rows but keep the loaded messages', () => {
    const message = { id: 1, text: 'hi', authorName: null, sentAt: 'x', forwardedAt: null };
    const loaded = [agent('a', { messages: [message] })];
    const { messages: _ignored, ...liveA } = agent('a', { status: 'completed', totalTokens: 5 });
    const { messages: _none, ...liveB } = agent('b', { startedAt: '2026-11-20T10:00:00Z' });
    const merged = mergeAgents(loaded, { a: liveA, b: liveB });

    assert.deepEqual(merged.map((row) => row.id), ['a', 'b']);
    assert.equal(merged[0].status, 'completed');
    assert.deepEqual(merged[0].messages, [message]);
    assert.deepEqual(merged[1].messages, []);
});

test('a replayed start event does not undo the progress or the end the page was loaded with', () => {
    const startedAt = '2026-11-20T10:00:00Z';
    const started = agent('a', { startedAt, toolUses: null, totalTokens: 0 });
    const progressed = agent('a', { startedAt, toolUses: 5, totalTokens: 52300, lastTool: 'Edit', summary: 'Adding columns' });

    assert.equal(mergeAgents([progressed], { a: started })[0].summary, 'Adding columns');
    assert.equal(mergeAgents([agent('a', { startedAt, lastTool: 'Bash' })], { a: started })[0].lastTool, 'Bash');
    assert.equal(mergeAgents([agent('a', { startedAt, status: 'completed' })], { a: started })[0].status, 'completed');
    // Newer progress, a stop request and a second start of the same agent still win.
    assert.equal(mergeAgents([progressed], { a: { ...progressed, toolUses: 6, summary: 'Testing' } })[0].summary, 'Testing');
    assert.equal(mergeAgents([progressed], { a: { ...progressed, stopRequestedAt: startedAt } })[0].stopRequestedAt, startedAt);
    assert.equal(mergeAgents([agent('a', { startedAt, status: 'completed' })], { a: agent('a', { startedAt: '2026-11-20T10:09:00Z' }) })[0].status, 'running');
});

test('a replayed earlier run of a resumed agent does not undo the later run the page was loaded with', () => {
    const [first, second] = ['2026-11-20T10:00:00Z', '2026-11-20T10:09:00Z'];
    const statusOf = (loaded, live) => mergeAgents([agent('a', loaded)], { a: agent('a', live) })[0].status;

    assert.equal(statusOf({ startedAt: second, status: 'completed' }, { startedAt: first }), 'completed');
    assert.equal(statusOf({ startedAt: second }, { startedAt: first, status: 'completed' }), 'running');
    assert.equal(statusOf({ startedAt: second }, { startedAt: second, status: 'completed' }), 'completed');
});

test('durations and tokens read like the mockup', () => {
    assert.equal(formatAgentDuration(372000), '6m 12s');
    assert.equal(formatAgentDuration(62000), '1m 02s');
    assert.equal(formatAgentDuration(28000), '28s');
    assert.equal(formatAgentDuration(3900000), '1h 05m');
    assert.equal(formatTokens(41210), '41k tokens');
    assert.equal(formatTokens(1500), '1.5k tokens');
    assert.equal(formatTokens(900), '900 tokens');
});

test('the card subtitle shows the live tool while collapsed and the totals otherwise', () => {
    const now = Date.parse('2026-11-20T10:06:12Z');
    const running = agent('a', { startedAt: '2026-11-20T10:00:00Z', totalTokens: 41210, toolUses: 23, lastTool: 'Write' });

    assert.equal(cardSubtitle(running, now, false), 'general-purpose · background · Running 6m 12s · now: Write');
    assert.equal(cardSubtitle(running, now, true), 'general-purpose · background · Running 6m 12s · 41k tokens · 23 tool uses');
    assert.equal(cardSubtitle(agent('a', { status: 'completed', durationMs: 544000, isBackground: false }), now, false), 'general-purpose · foreground · Finished after 9m 04s');
});

test('the row subtitle says what a running agent does, and how it ended', () => {
    const now = Date.now();

    assert.equal(rowSubtitle(agent('a', { summary: 'Checking the dark version', lastTool: 'Bash' }), now), 'Checking the dark version');
    assert.equal(rowSubtitle(agent('a', { lastTool: 'Bash', lastToolTarget: 'ls' }), now), 'Bash ls');
    assert.equal(rowSubtitle(agent('a'), now), 'Starting');
    assert.equal(rowSubtitle(agent('w', { kind: 'workflow', workflowProgress: [{ type: 'workflow_agent' }] }), now), '1 subagent');
    assert.equal(rowSubtitle(agent('s', { status: 'stopped', durationMs: 260000, summary: 'Halfway' }), now), 'Stopped after 4m 20s');
});

test('the line of an open agent leaves out what is not known yet', () => {
    const ended = agent('a', { status: 'completed', durationMs: 62000, toolUses: 9, totalTokens: 41210, model: 'claude-sonnet-5-5' });

    assert.equal(detailLine(ended, 0, { 'claude-sonnet-5-5': 'Sonnet 5.5' }), 'Finished after 1m 02s · 9 steps · 41k tokens · Sonnet 5.5');
    assert.equal(detailLine(agent('b', { startedAt: '2026-11-20T10:00:00Z', toolUses: 0, totalTokens: 0, model: null }), Date.parse('2026-11-20T10:00:03Z'), {}), 'Running 3s');
});

test('workflow phases tile done, running and waiting', () => {
    const progress = [
        { type: 'workflow_phase', index: 1, title: 'Capture' },
        { type: 'workflow_phase', index: 2, title: 'Review' },
        { type: 'workflow_phase', index: 3, title: 'Report' },
        { type: 'workflow_agent', phaseIndex: 1, state: 'done' },
        { type: 'workflow_agent', phaseIndex: 2, state: 'done' },
        { type: 'workflow_agent', phaseIndex: 2, state: 'done' },
        { type: 'workflow_agent', phaseIndex: 2, state: 'start' },
    ];

    assert.deepEqual(workflowPhases(progress), [
        { title: 'Capture', state: 'done', label: 'done' },
        { title: 'Review', state: 'running', label: '2 of 3 subagents' },
        { title: 'Report', state: 'waiting', label: 'waiting' },
    ]);
    assert.deepEqual(workflowPhases(null), []);
});

test('the tab count is what runs, or every subagent once nothing does, and leaves sub-threads out', () => {
    assert.equal(agentsTabCount([agent('a'), agent('b', { status: 'completed' })]), 1);
    assert.equal(agentsTabCount([agent('b', { status: 'completed' })]), 1);
    assert.equal(agentsTabCount([]), 0);
});

test('agents that woke Yak are grouped by the run they started', () => {
    const byRun = continuedByRun([agent('a', { followUpTurnId: 7 }), agent('b', { followUpTurnId: 7 }), agent('c')]);

    assert.deepEqual([...byRun.keys()], [7]);
    assert.equal(byRun.get(7).length, 2);
});

test('the now label shows a file by its name and other targets as they are', () => {
    assert.equal(nowLabel(agent('a', { lastTool: 'Write', lastToolTarget: '/workspace/mockups/crm-pipeline.html' })), 'Write crm-pipeline.html');
    assert.equal(nowLabel(agent('a', { lastTool: 'Bash', lastToolTarget: 'ls /a/b' })), 'Bash ls /a/b');
    assert.equal(nowLabel(agent('a', { lastTool: 'Read' })), 'Read');
    assert.equal(nowLabel(agent('a')), null);
    assert.equal(cardSubtitle(agent('a', { startedAt: '2026-11-20T10:00:00Z', lastTool: 'Write', lastToolTarget: '/w/crm-pipeline.html' }), Date.parse('2026-11-20T10:00:28Z'), false), 'general-purpose · background · Running 28s · now: Write crm-pipeline.html');
});

test('a log step matches the agent it started by tool call id, even when descriptions are equal', () => {
    const first = agent('one', { description: 'Same', toolUseId: 'toolu_1' });
    const second = agent('two', { description: 'Same', toolUseId: 'toolu_2' });
    const used = new Set();

    assert.equal(matchChild({ subject: 'Same', agentToolUseIds: ['toolu_2'] }, [first, second], used)?.id, 'two');
    assert.equal(matchChild({ subject: 'Same', agentToolUseIds: ['toolu_9'] }, [first, second], used), undefined);
    assert.equal(matchChild({ subject: 'Same' }, [first, second], new Set(['one']))?.id, 'two');
    assert.equal(matchChild({ subject: 'Other', agentToolUseIds: [] }, [first, second], used)?.id, 'one');
});

test('the sub-thread signature changes when a sub-thread appears or changes state', async () => {
    const { childrenSignature } = await import('./agentsState.ts');
    const none = childrenSignature({});
    const queued = childrenSignature({ c1: { sequence: 1, data: { state: 'queued' } } });
    const working = childrenSignature({ c1: { sequence: 2, data: { state: 'working' } } });

    assert.notEqual(none, queued);
    assert.notEqual(queued, working);
    assert.equal(working, childrenSignature({ c1: { sequence: 9, data: { state: 'working' } } }));
});

test('overlayChildren lays the live card state over loaded rows and leaves others alone', async () => {
    const { overlayChildren } = await import('./agentsState.ts');
    const rows = [{ id: 'a', state: 'queued', step: null, title: 'A' }, { id: 'b', state: 'done', step: null, title: 'B' }];

    assert.equal(overlayChildren(rows, {}), rows);

    const result = overlayChildren(rows, { a: { sequence: 3, data: { state: 'working', step: 'Reading' } } });

    assert.deepEqual(result[0], { id: 'a', state: 'working', step: 'Reading', title: 'A' });
    assert.equal(result[1], rows[1]);
});

test('overlayChildren never turns a research sub-thread into one waiting for a spot', async () => {
    const { overlayChildren, childDisplayState } = await import('./agentsState.ts');
    const rows = [{ id: 'r', kind: 'research', state: 'starting', step: null }, { id: 'i', kind: 'implement', state: 'starting', step: null }];
    const live = { r: { sequence: 1, data: { state: 'queued', step: null } }, i: { sequence: 2, data: { state: 'queued', step: null } } };
    const result = overlayChildren(rows, live);

    assert.equal(result[0].state, 'starting');
    assert.equal(result[1].state, 'queued');
    assert.equal(childDisplayState('queued', 'mockup'), 'queued');
    assert.equal(childDisplayState('working', 'research'), 'working');
});

test('the continued row names every agent of the run in finish order', async () => {
    const { continuedLabel } = await import('./agentsState.ts');
    const done = (id, finishedAt, durationMs = 0) => agent(id, { status: 'completed', finishedAt, durationMs });
    const [x, y, z, w] = [done('X', '2026-11-20T10:00:03Z', 39000), done('Y', '2026-11-20T10:00:01Z'), done('Z', '2026-11-20T10:00:02Z'), done('W', '2026-11-20T10:00:04Z')];

    assert.equal(continuedLabel([x]), 'X finished after 39s.');
    assert.equal(continuedLabel([x, y]), 'Y and X finished.');
    assert.equal(continuedLabel([x, y, z]), 'Y, Z and 1 more finished.');
    assert.equal(continuedLabel([x, y, z, w]), 'Y, Z and 2 more finished.');
    assert.equal(continuedLabel([x, agent('F', { status: 'failed', finishedAt: '2026-11-20T10:00:09Z' })]), 'X and F ended.');
});

test('the card id of an agent passes the app fragment rule', () => {
    const fragment = /^[A-Za-z0-9_-]{1,64}$/;

    assert.equal(agentCardId('a0f3c9'), 'agent-a0f3c9');
    assert.match(agentCardId('weird id/with:chars'), fragment);
    assert.match(agentCardId('x'.repeat(200)), fragment);
});

test('the app summary counts running agents and names the newest top-level card', () => {
    assert.deepEqual(agentsForApp([]), { running: 0, newest: null });
    assert.deepEqual(agentsForApp([agent('done', { status: 'completed' })]), { running: 0, newest: null });

    const rows = [
        agent('first', { startedAt: '2026-11-20T10:00:00Z' }),
        agent('second', { startedAt: '2026-11-20T10:05:00Z' }),
        agent('finished', { status: 'completed', startedAt: '2026-11-20T10:09:00Z' }),
    ];

    assert.deepEqual(agentsForApp(rows), { running: 2, newest: 'agent-second' });

    const nested = [...rows, agent('child', { parentTaskId: 'first', startedAt: '2026-11-20T10:08:00Z' })];

    assert.deepEqual(agentsForApp(nested), { running: 3, newest: 'agent-first' });
    assert.deepEqual(agentsForApp([agent('loop', { parentTaskId: 'loop' })]), { running: 1, newest: 'agent-loop' });
});

test('the app hears the summary on mount and after a thread switch, then only on a change', () => {
    const none = { running: 0, newest: null };

    assert.equal(needsAgentsReport(null, 'aaaaaaaa', none), true);
    assert.equal(needsAgentsReport({ threadId: 'aaaaaaaa', ...none }, 'aaaaaaaa', none), false);
    assert.equal(needsAgentsReport({ threadId: 'aaaaaaaa', ...none }, 'bbbbbbbb', none), true);
    assert.equal(needsAgentsReport({ threadId: 'aaaaaaaa', ...none }, 'aaaaaaaa', { running: 1, newest: 'agent-a' }), true);
    assert.equal(needsAgentsReport({ threadId: 'aaaaaaaa', running: 1, newest: 'agent-a' }, 'aaaaaaaa', { running: 1, newest: 'agent-b' }), true);
});
