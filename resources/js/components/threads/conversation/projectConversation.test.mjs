import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initialFeed, reduceFeed } from '../../../threads/realtime/feedReducer.ts';
import { mergeConversation } from './mergeConversation.ts';
import { projectConversation } from './projectConversation.ts';

const at = '2026-11-11T00:00:00Z';
const entry = (sequence, data) => ({ sequence, type: 'entry', createdAt: at, data });
const assistant = (sequence, messageId, blocks) => entry(sequence, { role: 'assistant', messageId, blocks });
const toolResult = (sequence, toolUseId, text) => entry(sequence, { role: 'tool_result', toolUseId, isError: false, text });
const use = (id, name, input = {}) => ({ type: 'tool_use', id, name, input });
const feedOf = (...events) => reduceFeed(initialFeed(), { kind: 'events', events });
const project = (feed) => projectConversation(feed.state, feed.entrySequences);

test('empty state projects nothing', () => {
    assert.deepEqual(project(initialFeed()), { items: [], readSequences: {} });
});

test('text and thinking blocks are keyed by message and block index', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'thinking', text: 'hm' }, { type: 'text', text: 'hello' }])));

    assert.deepEqual(items.map((item) => [item.kind, item.key, item.sequence, item.text]), [
        ['thinking', 'm1:0', 1, 'hm'],
        ['text', 'm1:1', 1, 'hello'],
    ]);
});

test('consecutive tool uses become one tools item with joined results', () => {
    const { items } = project(
        feedOf(assistant(1, 'm1', [use('a', 'Read'), use('b', 'Read')]), toolResult(2, 'a', 'file a'), toolResult(3, 'b', 'file b')),
    );

    assert.equal(items.length, 1);
    assert.equal(items[0].kind, 'tools');
    assert.equal(items[0].key, 'tools:m1:0');
    assert.equal(items[0].text, 'Read 2 files');
    assert.equal(items[0].detail, 'file a\n\nfile b');
});

test('Edit, MultiEdit and Write fold into one edits item', () => {
    const { items } = project(
        feedOf(
            assistant(1, 'm1', [
                use('a', 'Edit', { file_path: 'a.php', old_string: 'x', new_string: 'y\nz' }),
                use('b', 'Write', { file_path: 'b.php', content: '1\n2\n3' }),
                use('c', 'MultiEdit', { file_path: 'a.php', edits: [{ old_string: 'p\nq', new_string: 'r' }] }),
            ]),
        ),
    );

    assert.equal(items.length, 1);
    assert.deepEqual(items[0], { kind: 'edits', key: 'edits:m1', sequence: 1, role: 'assistant', files: ['a.php', 'b.php'], added: 6, removed: 3, editCount: 3, toolUseIds: ['a', 'b', 'c'] });
});

test('every result entry keeps its own item', () => {
    const result = (text) => ({ role: 'result', subtype: 'success', isError: false, text, costUsd: 0, durationMs: 0, numTurns: 1 });
    const { items } = project(feedOf(entry(4, result('one')), entry(7, result('two'))));

    assert.deepEqual(items.map((item) => item.key), ['result:4', 'result:7']);
});

test('a user entry with a uuid only yields a read sequence', () => {
    const { items, readSequences } = project(feedOf(entry(5, { role: 'user', uuid: 'u1', kind: 'prompt', text: 'hi' }), entry(6, { role: 'user', kind: 'steer', text: 'x' })));

    assert.deepEqual(items, []);
    assert.deepEqual(readSequences, { u1: 5 });
});

test('streaming text becomes a trailing item that a stored block replaces after merge; tool_input is skipped', () => {
    const delta = (sequence, blockKey, kind, text) => ({ sequence, type: 'delta', createdAt: at, data: { blockKey, kind, text, offset: 0 } });
    const streaming = project(feedOf(delta(1, 'm1:0', 'text', 'hel'), delta(2, 'm1:1', 'tool_input', '{}')));

    assert.deepEqual(streaming.items.map((item) => [item.key, item.sequence]), [['m1:0', 3]]);

    const stored = project(feedOf(assistant(3, 'm1', [{ type: 'text', text: 'hello' }])));
    const merged = mergeConversation([], [], [...streaming.items, ...stored.items]);

    assert.equal(merged.length, 1);
    assert.equal(merged[0].item.text, 'hello');
});

test('replay yields identical keys and merge never duplicates tools or edits', () => {
    const events = [
        assistant(1, 'm1', [{ type: 'text', text: 'a' }, use('t', 'Read'), use('e', 'Edit', { file_path: 'f', old_string: 'a', new_string: 'b' })]),
        toolResult(2, 't', 'out'),
    ];
    const first = project(feedOf(...events));
    const redelivered = project(reduceFeed(feedOf(...events), { kind: 'events', events: [events[0], events[1]] }));
    const reprojected = project(feedOf(...events));
    const keys = (projection) => projection.items.map((item) => item.key);

    assert.deepEqual(keys(first), ['m1:0', 'tools:m1:1', 'edits:m1']);
    assert.deepEqual(keys(redelivered), keys(first));
    assert.deepEqual(keys(reprojected), keys(first));

    const merged = mergeConversation([], [], [...first.items, ...redelivered.items, ...reprojected.items]);

    assert.deepEqual(merged.map((entry) => entry.item.key), keys(first));
});

const childEvent = (sequence, childThreadId, state, extra = {}) => ({
    sequence,
    type: 'child',
    createdAt: at,
    data: { childThreadId, name: `child-${childThreadId}`, kind: 'implement', model: 'sonnet', state, step: null, resultSummary: null, branch: null, messagesPaused: false, ...extra },
});

test('projects the latest child state into one card at its first position', () => {
    const { items } = project(
        feedOf(assistant(1, 'm1', [{ type: 'text', text: 'hi' }]), childEvent(2, 7, 'queued'), assistant(3, 'm2', [{ type: 'text', text: 'later' }]), childEvent(4, 7, 'working', { step: 'Grep' })),
    );

    const ordered = mergeConversation([], [], items).map((entry) => entry.item);
    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'child:7', 'm2:0']);
    const card = items.find((item) => item.kind === 'child');
    assert.equal(card.sequence, 2);
    assert.equal(card.child.state, 'working');
    assert.equal(card.child.step, 'Grep');
});

test('keeps one card per child', () => {
    const { items } = project(feedOf(childEvent(1, 7, 'queued'), childEvent(2, 8, 'queued')));

    assert.deepEqual(items.map((item) => item.key), ['child:7', 'child:8']);
});

const repositoryEvent = (sequence, repo, state, extra = {}) => ({
    sequence,
    type: 'repository',
    createdAt: at,
    data: { repo, role: 'changes', state, path: '/home/yak/extras/docs', reason: null, cloneSeconds: null, setupSeconds: null, output: null, error: null, ...extra },
});

test('a later repository event replaces the earlier card at its first position', () => {
    const { items } = project(
        feedOf(assistant(1, 'm1', [{ type: 'text', text: 'hi' }]), repositoryEvent(2, 'acme/docs', 'running'), assistant(3, 'm2', [{ type: 'text', text: 'later' }]), repositoryEvent(4, 'acme/docs', 'done')),
    );

    const ordered = mergeConversation([], [], items).map((entry) => entry.item);
    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'repository:acme/docs', 'm2:0']);
    const card = items.find((item) => item.kind === 'repository');
    assert.equal(card.sequence, 2);
    assert.equal(card.repository.state, 'done');
});

test('keeps one card per repository', () => {
    const { items } = project(feedOf(repositoryEvent(1, 'acme/docs', 'running'), repositoryEvent(2, 'acme/lib', 'no_access')));

    assert.deepEqual(items.map((item) => item.key), ['repository:acme/docs', 'repository:acme/lib']);
});

test('a connected card replaces the card that waited for the repository, and only that one', () => {
    const { items } = project(feedOf(repositoryEvent(1, 'acme/docs', 'no_access'), repositoryEvent(2, 'acme/lib', 'no_access'), repositoryEvent(3, 'acme/docs', 'connected')));

    assert.deepEqual(items.map((item) => [item.key, item.repository.state]), [['repository:acme/docs', 'connected'], ['repository:acme/lib', 'no_access']]);
});

test('a tools item is running until every tool use has a result', () => {
    const open = project(feedOf(assistant(1, 'm1', [use('a', 'Bash'), use('b', 'Bash')]), toolResult(2, 'a', 'ok')));
    assert.equal(open.items[0].running, true);

    const done = project(feedOf(assistant(1, 'm1', [use('a', 'Bash')]), toolResult(2, 'a', 'ok')));
    assert.equal(done.items[0].running, undefined);
    assert.equal(done.items[0].durationMs, undefined);
});

test('text items carry the model from the session init entry', () => {
    const { items } = project(feedOf(entry(1, { role: 'system', subtype: 'init', model: 'claude-sonnet-5-5' }), assistant(2, 'm1', [{ type: 'text', text: 'hi' }, { type: 'thinking', text: 'hm' }])));

    assert.deepEqual(items.map((item) => [item.kind, item.model]), [['text', 'claude-sonnet-5-5'], ['thinking', undefined]]);
});

test('a result that repeats the final assistant text is dropped, and kept when no assistant text came before it', () => {
    const result = (text) => ({ role: 'result', subtype: 'success', isError: false, text, costUsd: 0, durationMs: 0, numTurns: 1 });
    const repeated = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'All done. Fixed it.' }]), entry(2, result('All done. Fixed it.'))));
    const contained = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'Intro\n\nAll done.' }]), entry(2, result('All done.'))));
    const fallback = project(feedOf(entry(2, result('Only the result'))));

    assert.deepEqual(repeated.items.map((item) => item.kind), ['text']);
    assert.deepEqual(contained.items.map((item) => item.kind), ['text']);
    assert.deepEqual(fallback.items.map((item) => item.kind), ['result']);
});

test('assistant text carries its server-rendered html', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: '## Hi', html: '<h2>Hi</h2>' }])));

    assert.equal(items[0].html, '<h2>Hi</h2>');
});

test('a result without text shows no message', () => {
    const failed = { role: 'result', subtype: 'error_during_execution', isError: true, text: null, costUsd: 0, durationMs: 0, numTurns: 0 };

    assert.deepEqual(project(feedOf(entry(1, failed), entry(2, failed), entry(3, { ...failed, text: ' ' }))).items, []);
});

test('a tools item carries one step per tool use, with its label, result and failure', () => {
    const { items } = project(
        feedOf(
            assistant(1, 'm1', [use('a', 'Read', { file_path: 'app/Login.php' }), use('b', 'Bash', { command: 'php artisan test' }), use('c', 'Grep', { pattern: 'intended' })]),
            toolResult(2, 'a', '<?php'),
            entry(3, { role: 'tool_result', toolUseId: 'b', isError: true, text: 'Tests: 1 failed' }),
        ),
    );

    assert.deepEqual(
        items[0].steps.map((step) => [step.category, step.label, step.failed, step.running, step.content.output]),
        [
            ['read', 'app/Login.php', false, false, '<?php'],
            ['command', 'php artisan test', true, false, 'Tests: 1 failed'],
            ['search', 'intended', false, true, null],
        ],
    );
});

const tools = (items) => items.filter((item) => item.kind === 'tools');

test('tool-only assistant messages merge into one group with no text items between', () => {
    const { items } = project(
        feedOf(
            ...['a', 'b', 'c', 'd', 'e'].map((id, index) => assistant(index + 1, `m${index}`, [{ type: 'text', text: '' }, use(id, 'Bash', { command: `echo ${id}` })])),
            ...['a', 'b', 'c', 'd', 'e'].map((id, index) => toolResult(10 + index, id, 'ok')),
            assistant(20, 'm9', [use('f', 'Read', { file_path: 'x.php' }), use('g', 'Read', { file_path: 'y.php' })]),
        ),
    );

    assert.equal(items.length, 1);
    assert.equal(items[0].steps.length, 7);
    assert.equal(items[0].text, 'Ran 5 commands, Read 2 files');
    assert.equal(items[0].key, 'tools:m0:1');
    assert.equal(items[0].running, true);
});

test('a lone tool call stays a one-step group', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [use('a', 'Bash', { command: 'ls' })]), toolResult(2, 'a', 'x')));

    assert.equal(tools(items).length, 1);
    assert.equal(items[0].steps.length, 1);
});

test('visible text splits groups', () => {
    const { items } = project(
        feedOf(
            assistant(1, 'm1', [use('a', 'Bash')]),
            assistant(2, 'm2', [use('b', 'Bash')]),
            assistant(3, 'm3', [{ type: 'text', text: 'Found it' }]),
            assistant(4, 'm4', [use('c', 'Bash')]),
        ),
    );

    assert.deepEqual(items.map((item) => [item.kind, item.steps?.length]), [['tools', 2], ['text', undefined], ['tools', 1]]);
});

test('an empty text block draws nothing and a person message splits groups', () => {
    const user = (sequence, uuid) => entry(sequence, { role: 'user', uuid, text: 'hi' });
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: '  ' }, use('a', 'Bash')]), user(2, 'u1'), assistant(3, 'm2', [use('b', 'Bash')])));

    assert.deepEqual(items.map((item) => item.kind), ['tools', 'tools']);
});

test('the group is running while its last call has no result', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [use('a', 'Bash')]), toolResult(2, 'a', 'x'), assistant(3, 'm2', [use('b', 'Bash')])));

    assert.equal(items.length, 1);
    assert.equal(items[0].running, true);
    assert.deepEqual(items[0].steps.map((step) => step.running), [false, true]);
});

test('a steer read at sequence 3 sits before the later tool group at 6 and after the group at 1', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [use('a', 'Read')]), toolResult(2, 'a', 'x'), assistant(4, 'm2', [{ type: 'text', text: 'between' }]), assistant(6, 'm3', [use('b', 'Read')]), toolResult(7, 'b', 'y')));
    const steer = { id: 's1', uuid: 's1', state: 'read', readAfterSequence: 3, sentAt: at, text: 'steer' };
    const merged = mergeConversation([steer], [], items);

    assert.deepEqual(merged.map((entry) => (entry.type === 'person' ? 'steer' : entry.item.key)), ['tools:m1:0', 'steer', 'm2:0', 'tools:m3:0']);
});

test('a message anchored at an item sequence follows that item', () => {
    const { items } = project(feedOf(assistant(3, 'm1', [{ type: 'text', text: 'a' }]), assistant(6, 'm2', [{ type: 'text', text: 'b' }])));
    const steer = { id: 's1', uuid: 's1', state: 'read', readAfterSequence: 3, sentAt: at, text: 'steer' };

    assert.deepEqual(mergeConversation([steer], [], items).map((entry) => (entry.type === 'person' ? 'steer' : entry.item.key)), ['m1:0', 'steer', 'm2:0']);
});

test('an Agent or Workflow call becomes its own card and splits the tool run around it', () => {
    const { items } = project(
        feedOf(assistant(1, 'm1', [use('t1', 'Read', { file_path: 'a.php' }), use('toolu_agent', 'Agent', { description: 'Build mockups' }), use('t2', 'Bash', { command: 'ls' }), use('toolu_flow', 'Workflow', { workflow: 'review' })])),
    );

    assert.deepEqual(items.map((item) => [item.kind, item.toolUseId ?? null, item.kind === 'agent' ? item.text : null]), [
        ['tools', null, null],
        ['agent', 'toolu_agent', 'Build mockups'],
        ['tools', null, null],
        ['agent', 'toolu_flow', 'review'],
    ]);
});

test('streaming and final items share a key', () => {
    const delta = { sequence: 1, type: 'delta', createdAt: '2026-11-11T00:00:05Z', data: { blockKey: 'msg_1:1', kind: 'text', text: 'hel', offset: 0 } };
    const streaming = project(feedOf(delta)).items[0];
    const final = project(feedOf(entry(2, { role: 'assistant', messageId: 'msg_1', blockIndex: 1, startedAt: '2026-11-11T00:00:05Z', blocks: [{ type: 'text', text: 'hello' }] }))).items[0];

    assert.equal(streaming.key, 'msg_1:1');
    assert.equal(final.key, streaming.key);
    assert.equal(final.at, streaming.at);
    assert.equal(streaming.streaming, true);
});

test('two blocks of one message never share a key', () => {
    const { items } = project(feedOf(
        entry(1, { role: 'assistant', messageId: 'm1', blockIndex: 0, blocks: [{ type: 'text', text: 'a' }] }),
        entry(2, { role: 'assistant', messageId: 'm1', blockIndex: 1, blocks: [{ type: 'text', text: 'b' }] }),
    ));

    assert.deepEqual(items.map((item) => item.key), ['m1:0', 'm1:1']);
});

test('a streaming item carries the turn model and its start time', () => {
    const { items } = project(feedOf(
        entry(1, { role: 'system', subtype: 'init', model: 'claude-x' }),
        { sequence: 2, type: 'delta', createdAt: '2026-11-11T00:00:09Z', data: { blockKey: 'm1:0', kind: 'text', text: 'hi', offset: 0 } },
    ));

    assert.equal(items[0].model, 'claude-x');
    assert.equal(items[0].at, '2026-11-11T00:00:09Z');
});

test('a block seen mid-way is not projected and a cut-off entry is flagged', () => {
    const midway = { sequence: 1, type: 'delta', createdAt: at, data: { blockKey: 'm1:0', kind: 'text', text: 'x', offset: 9 } };

    assert.deepEqual(project(feedOf(midway)).items, []);
    assert.equal(project(feedOf(entry(1, { role: 'assistant', messageId: 'm1', blockIndex: 0, cutOff: true, cutReason: 'restarted', blocks: [{ type: 'text', text: 'x' }] }))).items[0].cutOff, true);
    assert.equal(project(feedOf(entry(1, { role: 'assistant', messageId: 'm1', blockIndex: 0, cutOff: true, cutReason: 'restarted', blocks: [{ type: 'text', text: 'x' }] }))).items[0].cutReason, 'restarted');
});

test("a streaming item's at is the opening delta's startedAt", () => {
    const opening = { sequence: 1, type: 'delta', createdAt: '2026-11-11T00:01:00Z', data: { blockKey: 'm1:0', kind: 'text', text: 'a', offset: 0, startedAt: '2026-11-11T00:00:59Z' } };

    assert.equal(project(feedOf(opening)).items[0].at, '2026-11-11T00:00:59Z');
});

test('a streaming text block shows only once its settled render has visible words, already formatted', () => {
    const delta = (sequence, text, offset) => ({ sequence, type: 'delta', createdAt: at, data: { blockKey: 'm1:0', kind: 'text', text, offset } });

    for (const opening of ['##', '**', '- ', '1.', '|', '`', '\n\n', '```clarification\n{"questions": [']) {
        assert.deepEqual(project(feedOf(delta(1, opening, 0))).items, [], JSON.stringify(opening));
    }

    const [item] = project(feedOf(delta(1, '##', 0), delta(2, ' Plan\n\nStep', 2))).items;

    assert.equal(item.streaming, true);
    assert.match(item.html, /^<h2>Plan<\/h2>/);
});

const priya = { id: 2, name: 'Priya Nair', firstName: 'Priya', initials: 'PN', avatarUrl: null, colour: 1 };
const actionEvent = (sequence, kind = 'turn.stopped') => ({ sequence, type: 'action', createdAt: at, data: { kind, actor: priya, forPerson: null, text: null } });

test('places an action between the entries around its sequence', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'first' }]), actionEvent(2), assistant(3, 'm2', [{ type: 'text', text: 'later' }])));

    const ordered = mergeConversation([], [], items).map((entry) => entry.item);
    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'action:2', 'm2:0']);
    assert.equal(items.find((item) => item.kind === 'action').action.actor.firstName, 'Priya');
});

test('the queue action kinds project to rows', () => {
    for (const kind of ['queue.resumed', 'queue.reordered', 'queue.started']) {
        const { items } = project(feedOf(actionEvent(2, kind)));

        assert.equal(items.filter((item) => item.kind === 'action').length, 1, kind);
    }
});

test('an action of a kind the client does not know projects to nothing', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'first' }]), actionEvent(2, 'thread.unknown')));

    assert.deepEqual(items.map((item) => item.key), ['m1:0']);
});

test('keeps an action after a read message that came before it', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'first' }]), actionEvent(3), assistant(4, 'm2', [{ type: 'text', text: 'later' }])));
    const history = { id: 'h1', uuid: 'h1', state: 'read', readAfterSequence: null, sentAt: at, text: 'old' };
    const asked = { id: 'a1', uuid: 'a1', state: 'read', readAfterSequence: 2, sentAt: at, text: 'asked' };
    const merged = mergeConversation([asked, history], [], items);

    assert.deepEqual(merged.map((entry) => (entry.type === 'person' ? entry.message.id : entry.item.key)), ['h1', 'm1:0', 'a1', 'action:3', 'm2:0']);
});

const commentEvent = (sequence, id) => ({ sequence, type: 'comment', createdAt: at, data: { id, author: { id: 2, name: 'Jonas Lund', firstName: 'Jonas', initials: 'JL', avatarUrl: null, colour: 2 }, html: '<p>The Won column</p>', mentions: [], isFirst: id === 1 } });

test('projects each comment as its own item at its sequence, between the items around it', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'first' }]), commentEvent(2, 1), commentEvent(3, 2), assistant(4, 'm2', [{ type: 'text', text: 'later' }])));
    const ordered = [...items].sort((a, b) => a.sequence - b.sequence);

    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'comment:1', 'comment:2', 'm2:0']);
    assert.equal(items.find((item) => item.kind === 'comment' && item.comment.id === 1).comment.isFirst, true);
    assert.equal(items.find((item) => item.key === 'comment:2').at, at);
});

const decisionEvent = (sequence, data) => ({ sequence, type: 'decision', createdAt: at, data });
const decisionData = (state, changes = {}) => ({ id: 7, state, choice: null, pick: null, first: { person: priya }, second: { person: priya }, ...changes });

test('a decision projects the card at its first sequence, the variants card and the outcome line later', () => {
    const { items } = project(
        feedOf(
            assistant(1, 'm1', [{ type: 'text', text: 'first' }]),
            decisionEvent(2, decisionData('open')),
            assistant(3, 'm2', [{ type: 'text', text: 'between' }]),
            decisionEvent(4, decisionData('variants', { choice: 'both' })),
            assistant(5, 'm3', [{ type: 'text', text: 'built' }]),
            decisionEvent(6, decisionData('settled', { choice: 'both', pick: 'a' })),
        ),
    );
    const ordered = [...items].sort((a, b) => a.sequence - b.sequence);

    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'decision:7', 'm2:0', 'decision-variants:7', 'm3:0', 'decision-outcome:7']);
    assert.equal(items.find((item) => item.key === 'decision:7').decision.pick, 'a');
});

test('an open decision projects only the card', () => {
    const { items } = project(feedOf(decisionEvent(2, decisionData('open'))));

    assert.deepEqual(items.map((item) => item.key), ['decision:7']);
});

test('the plan and checklist action kinds project to rows', () => {
    for (const kind of ['plan.started', 'plan.part_changed', 'plan.part_left_out', 'plan.part_retried', 'checklist.ticked', 'checklist.cleared', 'thread.renamed']) {
        const { items } = project(feedOf(actionEvent(2, kind)));

        assert.equal(items.filter((item) => item.kind === 'action').length, 1, kind);
    }
});

test('a choice shows its two pages and no question about whose request goes first', () => {
    const { items } = project(feedOf({ sequence: 2, type: 'decision', createdAt: at, data: { id: 4, kind: 'choice', state: 'variants', pick: null } }));

    assert.deepEqual(items.map((item) => item.kind), ['decisionVariants']);
});

test('a line between this thread and a sub-thread keeps its place among the events', () => {
    const line = { threadId: 'abcd1234', name: 'website', direction: 'sent', kind: 'brief', text: 'Change the links', at: '2026-12-12T19:12:00Z', seconds: null };
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'hello' }]), { sequence: 2, type: 'stack.message', createdAt: at, data: line }));

    assert.deepEqual(items[1], { kind: 'stackMessage', key: 'stack:2', sequence: 2, role: 'assistant', at: line.at, stackMessages: [line] });
});

test("Yak's own tools draw no step, and a connected service reads as words", () => {
    const { items } = project(feedOf(assistant(1, 'm1', [use('a', 'mcp__yak__update_steps'), use('b', 'mcp__yak__read_thread'), use('d', 'mcp__yak__send_api_request'), use('c', 'mcp__linear__get_issue')])));

    assert.deepEqual(items.map((item) => item.steps.map((step) => step.label)), [['Read another thread', 'Sent an API request', 'linear: get issue']]);
});

test('a query of a connected service names its SQL on the row and carries it into the detail', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [
        use('a', 'mcp__metabase-acme__execute_sql', { database_id: 1, sql: 'SELECT 1\n  FROM users', prompt: null }),
        use('b', 'mcp__metabase-acme__execute_query', { query: { database: 1 }, cursor: null, prompt: 'How many users?' }),
        use('c', 'mcp__linear__get_issue', { id: 'A-1' }),
    ])));

    assert.deepEqual(items[0].steps.map(({ tool, label, content }) => [tool, label, content.query]), [
        ['metabase-acme', 'SELECT 1 FROM users', { language: 'sql', text: 'SELECT 1\n  FROM users' }],
        ['', 'metabase-acme: execute query', { language: 'json', text: JSON.stringify({ query: { database: 1 } }, null, 2) }],
        ['', 'linear: get issue', undefined],
    ]);
});

test('only the newest public_limit card is the latest, and a person, CI or stack prompt after it changes nothing', () => {
    const first = { sequence: 2, type: 'public_limit', createdAt: at, data: { source: 'Tracker', needed: 'ENG-1' } };
    const second = { sequence: 3, type: 'public_limit', createdAt: at, data: { source: 'Logs', needed: 'the last line' } };
    const cards = (...events) => project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'hi' }]), ...events)).items.filter((item) => item.kind === 'publicLimit');

    assert.deepEqual(cards(first).map((item) => [item.key, item.publicLimit, item.isLatest]), [['public-limit:2', first.data, true]]);
    assert.deepEqual(cards(first, second).map((item) => item.isLatest), [false, true]);
    assert.deepEqual(cards(first, second, entry(4, { role: 'user', text: 'CI failed on the branch', kind: 'prompt' })).map((item) => item.isLatest), [false, true]);
    assert.equal(cards(first, { sequence: 3, type: 'message.state', createdAt: at, data: { uuid: 'u1', state: 'cancelled' } })[0].isLatest, true);
});

test('a separate thread is a card of its own at the sequence where it started', () => {
    const data = { key: '7', state: 'started', files: 0, missing: [], thread: null };
    const items = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'before' }]), { sequence: 2, type: 'separate_thread', createdAt: at, data }, assistant(3, 'm2', [{ type: 'text', text: 'after' }]))).items;
    const cards = items.filter((item) => item.kind === 'separateThread');

    assert.deepEqual(cards.map((item) => [item.key, item.sequence, item.separateThread]), [['separate-thread:7', 2, data]]);
});

const cardEvent = (sequence, turnId, names) => ({
    sequence,
    type: 'api_requests.card',
    createdAt: at,
    data: { turnId, lines: names.map((name) => ({ requestId: `r-${name}`, responseId: `s-${name}`, name })), fingerprint: null, isStale: false },
});

test('keeps the latest API requests card of a turn at the place of its latest event', () => {
    const { items } = project(
        feedOf(assistant(1, 'm1', [{ type: 'text', text: 'hi' }]), cardEvent(2, 7, ['Lists orders']), assistant(3, 'm2', [{ type: 'text', text: 'later' }]), cardEvent(4, 7, ['Lists orders', 'Finds one order'])),
    );

    const ordered = mergeConversation([], [], items).map((entry) => entry.item);
    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'm2:0', 'api-requests:7']);
    assert.equal(items.find((item) => item.kind === 'apiRequests').apiRequests.lines.length, 2);
});

test('a redrawn API requests card keeps the place of the card it replaces', () => {
    const redraw = { ...cardEvent(4, 7, ['Lists orders']), data: { ...cardEvent(4, 7, ['Lists orders']).data, isStale: true, isRedraw: true } };
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'hi' }]), cardEvent(2, 7, ['Lists orders']), assistant(3, 'm2', [{ type: 'text', text: 'later' }]), redraw));

    const ordered = mergeConversation([], [], items).map((entry) => entry.item);
    assert.deepEqual(ordered.map((item) => item.key), ['m1:0', 'api-requests:7', 'm2:0']);
    assert.equal(items.find((item) => item.kind === 'apiRequests').apiRequests.isStale, true);
});

test('keeps one API requests card per turn', () => {
    const { items } = project(feedOf(cardEvent(1, 7, ['A']), cardEvent(2, 8, ['B'])));

    assert.deepEqual(items.map((item) => item.key), ['api-requests:7', 'api-requests:8']);
});

test('a compaction shows as running until its boundary, which stays as a marker', () => {
    const compacting = entry(1, { role: 'system', subtype: 'compacting' });
    const boundary = entry(2, { role: 'system', subtype: 'compact_boundary', trigger: 'manual', preTokens: 49_398, postTokens: 21_543, durationMs: null });

    assert.deepEqual(project(feedOf(compacting)).items.map((item) => item.kind), ['compacting']);

    const { items } = project(feedOf(compacting, boundary));
    assert.deepEqual(items.map((item) => item.kind), ['compaction']);
    assert.deepEqual(items[0].compaction, { trigger: 'manual', preTokens: 49_398, postTokens: 21_543 });
});

test('a compaction that ends without a boundary stops showing once Claude writes again', () => {
    const { items } = project(feedOf(entry(1, { role: 'system', subtype: 'compacting' }), assistant(2, 'm1', [{ type: 'text', text: 'Carrying on' }])));

    assert.deepEqual(items.map((item) => item.kind), ['text']);
});

const hold = (id, toolUseId, answer = null) => ({ id, toolUseId, answer, title: id, createdAt: at });

test('a held step ends the turn that made its call, and one card stands for every open step', () => {
    const feed = feedOf(
        assistant(1, 'm1', [use('t1', 'Bash'), use('t2', 'Bash')]),
        toolResult(2, 't1', 'held'),
        assistant(3, 'm2', [{ type: 'text', text: 'Waiting for an answer.' }]),
        assistant(4, 'm3', [use('t0', 'Bash')]),
    );
    const { items } = projectConversation(feed.state, feed.entrySequences, [], [hold('h0', 'gone', 'allow_once'), hold('h1', 't1'), hold('h2', 't2')]);
    const holds = items.filter((item) => item.kind === 'hold');

    assert.deepEqual(holds.map((item) => [item.key, item.sequence, item.otherHolds.map((other) => other.id)]), [['hold:h2', 4, ['h1']]]);
    assert.deepEqual(items.filter((item) => item.kind === 'tools').map((item) => item.steps.map((step) => step.key)), [['tool:t0']]);
});

test('an answered step stays where its turn ended, before the reply that answered it', () => {
    const feed = feedOf(
        assistant(1, 'm1', [use('t1', 'Bash')]),
        assistant(2, 'm2', [{ type: 'text', text: 'Waiting.' }]),
        entry(3, { role: 'user', uuid: 'u1', text: 'Go on', kind: 'steer' }),
        assistant(4, 'm3', [{ type: 'text', text: 'Pushed.' }]),
    );
    const { items } = projectConversation(feed.state, feed.entrySequences, [], [hold('h1', 't1', 'allow_once')]);

    assert.deepEqual(items.filter((item) => item.kind === 'hold').map((item) => [item.key, item.sequence, item.otherHolds]), [['hold:h1', 2, undefined]]);
});

test('a held step stops at the result of its turn when no message of a person follows', () => {
    const feed = feedOf(
        assistant(1, 'm1', [use('t1', 'Bash')]),
        entry(2, { role: 'result', subtype: 'success', isError: false, text: '' }),
        assistant(3, 'm2', [{ type: 'text', text: 'Pushed.' }]),
    );
    const { items } = projectConversation(feed.state, feed.entrySequences, [], [hold('h1', 't1', 'allow_once')]);

    assert.equal(items.find((item) => item.kind === 'hold').sequence, 2);
});

test('a new session that ended allowed statements shows at its place', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'Pushed.' }]), { sequence: 2, type: 'allowances.ended', createdAt: at, data: { count: 2, ids: ['a1', 'a2'] } }));

    assert.deepEqual(items.map((item) => [item.kind, item.sequence]), [['text', 1], ['allowancesEnded', 2]]);
    assert.deepEqual(items[1].allowancesEnded, { count: 2, ids: ['a1', 'a2'] });
});

test('a session without auto mode shows as one line at its place', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'On it.' }]), { sequence: 2, type: 'auto_mode.off', createdAt: at, data: { cause: 'the session runs in default mode' } }));

    assert.deepEqual(items.map((item) => [item.kind, item.sequence]), [['text', 1], ['autoModeOff', 2]]);
    assert.deepEqual(items[1].autoModeOff, { cause: 'the session runs in default mode' });
});

const question = { type: 'tool_use', id: 'q', name: 'AskUserQuestion', input: { questions: [] } };

test('a note right before a question shows as a normal reply, also when it came as thinking', () => {
    const { items } = project(
        feedOf(
            entry(1, { role: 'system', subtype: 'init', model: 'claude-opus-5-5' }),
            assistant(2, 'm1', [{ type: 'thinking', text: '' }]),
            entry(3, { role: 'assistant', messageId: 'm1', blocks: [{ type: 'thinking', text: 'I propose **two** steps.' }], blockIndex: 1 }),
            assistant(4, 'm1', [question]),
        ),
    );

    assert.deepEqual(items.map((item) => [item.kind, item.key, item.isQuestionNote]), [['text', 'm1:1', true], ['tools', 'tools:m1:0', undefined]]);
    assert.match(items[0].html, /<strong>two<\/strong>/);
    assert.equal(items[0].model, 'claude-opus-5-5');
});

test('thinking stays thinking when another step or message sits between it and the question', () => {
    const note = { type: 'thinking', text: 'hm' };
    const kinds = (...events) => project(feedOf(...events)).items.filter((item) => item.kind !== 'tools').map((item) => [item.kind, item.isQuestionNote]);

    assert.deepEqual(kinds(assistant(1, 'm1', [note, use('a', 'Read'), question])), [['thinking', undefined]]);
    assert.deepEqual(kinds(assistant(1, 'm1', [note]), assistant(2, 'm2', [question])), [['thinking', undefined]]);
    assert.deepEqual(kinds(assistant(1, 'm1', [note, use('a', 'Read')])), [['thinking', undefined]]);
});

const apiRetry = (sequence, attempt) => entry(sequence, { role: 'system', subtype: 'api_retry', cause: 'overloaded', attempt, maxRetries: 10 });

test('tries of Claude Code show as one row with the newest number, until Claude writes', () => {
    const waiting = project(feedOf(apiRetry(1, 3), apiRetry(2, 4)));

    assert.deepEqual(waiting.items.map((item) => [item.kind, item.apiRetry.attempt]), [['apiRetry', 4]]);

    const answered = project(feedOf(apiRetry(1, 3), assistant(2, 'm1', [{ type: 'text', text: 'Done.' }])));

    assert.deepEqual(answered.items.map((item) => item.kind), ['text']);
});

test('a pause of Claude that is over shows at its place', () => {
    const { items } = project(feedOf(assistant(1, 'm1', [{ type: 'text', text: 'On it.' }]), { sequence: 2, type: 'claude.back', createdAt: at, data: { cause: 'overloaded', seconds: 300 } }));

    assert.deepEqual(items.map((item) => [item.kind, item.sequence]), [['text', 1], ['claudeBack', 2]]);
    assert.deepEqual(items[1].claudeBack, { cause: 'overloaded', seconds: 300 });
});
