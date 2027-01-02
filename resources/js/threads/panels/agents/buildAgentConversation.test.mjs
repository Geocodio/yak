import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildAgentConversation, agentFeedStatus, entriesOfAgent } from './buildAgentConversation.ts';

const at = (second) => new Date(Date.UTC(2026, 2, 2, 9, 0, second)).toISOString();
const says = (sequence, text) => ({ sequence, at: at(sequence), entry: { role: 'assistant', messageId: 'm1', blocks: [{ type: 'text', text }] } });
const runs = (sequence, id, name = 'Bash', input = { command: `run ${id}` }) => ({ sequence, at: at(sequence), entry: { role: 'assistant', messageId: 'm1', blocks: [{ type: 'tool_use', id, name, input }] } });
const answers = (sequence, id) => ({ sequence, at: at(sequence), entry: { role: 'tool_result', toolUseId: id, isError: false, text: 'ok' } });
const message = (id, forwardedAt) => ({ id, text: `Message ${id}`, authorName: 'Jane Cooper', sentAt: at(1), forwardedAt });
const shape = (entries) => entries.map((entry) => (entry.type === 'person' ? `person:${entry.message.text}${entry.pending ? ':waiting' : ''}` : `${entry.item.kind}${entry.item.isLive ? ':live' : ''}:${entry.item.text}`));
const build = (entries, messages = [], options = {}) => buildAgentConversation(entries, messages, { isWorking: false, openKeys: new Set(), ...options });

test('a finished agent reads as its first words, one line of steps and its report', () => {
    const entries = build([says(1, 'I start.'), runs(2, 'a'), answers(3, 'a'), says(4, 'Now the edit.'), runs(5, 'b', 'Edit', { file_path: '/a.ts', old_string: 'x', new_string: 'y' }), answers(6, 'b'), says(7, 'All done.')]);

    assert.deepEqual(shape(entries), ['text:I start.', 'steps:Edited 1 file, ran 1 command', 'text:All done.']);
    assert.equal(entries[1].item.stepCount, 2);
});

test('the steps of a working agent are the live line, below its newest words', () => {
    assert.deepEqual(shape(build([runs(1, 'a'), says(2, 'Halfway.')], [], { isWorking: true })), ['text:Halfway.', 'steps:live:Ran 1 command']);
});

test('a step without a result runs only while the agent does', () => {
    const steps = (isWorking) => build([runs(1, 'a'), answers(2, 'a'), runs(3, 'b')], [], { isWorking })[0].item.members[0];

    assert.deepEqual(steps(true).steps.map((step) => step.running), [false, true]);
    assert.deepEqual(steps(false).steps.map((step) => step.running), [false, false]);
    assert.equal(steps(false).running, false);
});

test('blocks of one message keep keys of their own', () => {
    const keys = build([runs(1, 'a'), runs(2, 'b', 'Write', { file_path: '/a', content: 'x' }), runs(3, 'c'), says(4, 'One.'), says(5, 'Two.')])
        .flatMap((entry) => [entry.item.key, ...(entry.item.members ?? []).map((member) => member.key)]);

    assert.equal(new Set(keys).size, keys.length);
});

test('a message sits where Yak passed it on, and one that waits is last', () => {
    const entries = build([runs(1, 'a'), answers(2, 'a'), runs(4, 'b')], [message(2, null), message(1, at(3))], { isWorking: true });

    assert.deepEqual(shape(entries), ['steps:Ran 1 command', 'person:Message 1', 'steps:live:Ran 1 command', 'person:Message 2:waiting']);
});

test('a person has the initials of the first and the last word of the name', () => {
    const initials = (authorName) => build([], [{ ...message(1, null), authorName }])[0].message.authorInitials;

    assert.deepEqual(['Ada King Lovelace', 'Jane Cooper', 'ada', null].map(initials), ['AL', 'JC', 'A', 'Y']);
});

test('a follow-up of Yak stands where the agent went on', () => {
    const followUp = { sequence: 4, at: at(4), entry: { role: 'user', kind: 'steer', text: 'Also check **empty** owners.' } };
    const prompt = { sequence: 1, at: at(1), entry: { role: 'user', kind: 'prompt', uuid: 'u1', text: 'Review the import.' } };
    const entries = build([prompt, runs(2, 'a'), says(3, 'It is safe.'), followUp, runs(5, 'b'), says(6, 'Owners are fine too.')]);

    assert.deepEqual(shape(entries), ['steps:Ran 1 command', 'text:It is safe.', 'person:Also check **empty** owners.', 'steps:Ran 1 command', 'text:Owners are fine too.']);
    assert.equal(entries[2].message.authorName, 'Yak');
    assert.match(entries[2].message.bodyHtml, /<strong>empty<\/strong>/);
});

test('the card of an agent it started stays out of the steps line', () => {
    assert.deepEqual(shape(build([runs(1, 'a'), runs(2, 'child', 'Agent', { description: 'Check tokens' }), says(3, 'Done.')])), ['steps:Ran 1 command', 'agent:Check tokens', 'text:Done.']);
});

test('an agent owns the lines of its task id and of the call that started it', () => {
    const feed = { entries: { aone: [says(3, 'c')], toolu: [says(1, 'a')], other: [says(2, 'b')] }, connection: 'live', retry: () => {} };

    assert.deepEqual(entriesOfAgent(feed, { id: 'aone', toolUseId: 'toolu' }).map((entry) => entry.sequence), [1, 3]);
    assert.deepEqual(entriesOfAgent(feed, { id: 'new', toolUseId: null }), []);
});

test('steps load until the history has landed, and a lost connection keeps what is there', () => {
    const status = (connection, entries) => agentFeedStatus({ entries: {}, connection, retry: () => {} }, entries);

    assert.equal(status('catching-up', [says(1, 'a')]), 'loading');
    assert.equal(status('live', []), 'ready');
    assert.equal(status('offline', []), 'error');
    assert.equal(status('offline', [says(1, 'a')]), 'ready');
});
