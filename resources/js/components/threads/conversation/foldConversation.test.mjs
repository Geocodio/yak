import assert from 'node:assert/strict';
import { test } from 'node:test';
import { foldConversation, keyOfFragment, newestReplies, nextWatched, splitReply } from './foldConversation.ts';

const long = 'All three issues are real. ' + 'The fix needs changes in four repositories. '.repeat(24);
const event = (kind, key, sequence, extra = {}) => ({ type: 'event', item: { kind, key, sequence, role: 'assistant', at: `2026-12-12T19:${String(sequence % 60).padStart(2, '0')}:00Z`, ...extra } });
const text = (key, sequence, words = 'Short reply.', extra = {}) => event('text', key, sequence, { text: words, html: `<p>${words}</p>`, ...extra });
const step = (id, category = 'command', extra = {}) => ({ key: `tool:${id}`, category, label: `echo ${id}`, tool: 'Bash', failed: false, running: false, ...extra });
const tools = (key, sequence, steps, extra = {}) => event('tools', key, sequence, { steps, ...extra });
const edits = (key, sequence, files, editCount = files.length) => event('edits', key, sequence, { files, editCount, added: 1, removed: 0 });
const person = (id, anchor, extra = {}) => ({ type: 'person', pending: false, message: { id, uuid: id, text: 'Do it', sentAt: '2026-12-12T19:00:00Z', readAfterSequence: anchor, ...extra } });
const brief = (name, sequence) => event('stackMessage', `stack:${sequence}`, sequence, { stackMessages: [{ threadId: `t-${name}`, name, direction: 'sent', kind: 'brief', text: `Change ${name}`, at: '2026-12-12T19:12:00Z', seconds: null }] });
const run = (runId, afterSequence, extra = {}) => ({ runId, afterSequence, isActive: false, durationSeconds: 300, ...extra });
const fold = (entries, options = {}) => foldConversation(entries, { lastReadSequence: 1000, openKeys: new Set(), newestReplyKey: null, ...options });
const shape = (entries) => entries.map((entry) => (entry.type === 'person' ? entry.message.id : entry.item.kind === 'steps' ? `steps(${entry.item.members.map((member) => member.key).join(' ')})` : `${entry.item.key}${entry.item.fold ? `:${entry.item.fold}` : ''}`));

test('steps of one turn become one item with count and duration', () => {
    const folded = fold(
        [
            person('p1', 0),
            text('t1', 1, 'Let me look.'),
            tools('a', 2, [step(1), step(2), step(3, 'read')]),
            text('t2', 3, 'Found it.'),
            edits('e', 4, ['app/A.php', 'app/B.php'], 3),
            event('agent', 'agent:x', 5, { toolUseId: 'x' }),
            text('t3', 6, 'Done.'),
        ],
        { runs: [run('1', 6)] },
    );

    assert.deepEqual(shape(folded), ['p1', 'steps(t1 a t2 e agent:x)', 't3']);
    assert.equal(folded[1].item.stepCount, 7);
    assert.equal(folded[1].item.durationSeconds, 300);
    assert.equal(folded[1].item.sequence, 1);
    assert.equal(folded[1].item.text, 'Edited 2 files, ran 2 commands, read 1 file, asked 1 helper');
});

test('steps on both sides of a person, a comment or a long reply are separate lines, each with its own time', () => {
    const folded = fold([tools('a', 1, [step(1)]), text('t1', 4), person('steer', 4), tools('b', 5, [step(2)]), text('t2', 6, long), tools('c', 7, [step(3)]), text('t3', 9)], { runs: [run('1', 9)], newestReplyKey: 't2' });

    assert.deepEqual(shape(folded), ['steps(a)', 't1', 'steer', 'steps(b)', 't2:conclusion', 'steps(c)', 't3']);
    assert.deepEqual(folded.filter((entry) => entry.item?.kind === 'steps').map((entry) => entry.item.durationSeconds), [180, 60, 120]);
});

test('the steps of two turns never share a line', () => {
    const folded = fold([tools('a', 1, [step(1)]), tools('b', 5, [step(2)])], { runs: [run('1', 2), run('2', 6)] });

    assert.deepEqual(shape(folded), ['steps(a)', 'steps(b)']);
});

test('a turn with words only has no steps line', () => {
    assert.deepEqual(shape(fold([text('t1', 1), text('t2', 2)])), ['t1', 't2']);
});

test('nothing after the read position is folded', () => {
    const entries = [tools('a', 1, [step(1)]), text('t1', 2, long), person('p2', 2), tools('b', 11, [step(2)]), text('t2', 12), tools('c', 13, [step(3)]), text('t3', 14, long)];

    assert.deepEqual(shape(fold(entries, { lastReadSequence: 10 })), ['steps(a)', 't1:line', 'p2', 'b', 't2', 'c', 't3']);
    assert.deepEqual(fold(entries, { lastReadSequence: null }), entries);
});

test('comments, decisions, questions, failures, note outcomes and the reply to the newest request are never folded', () => {
    const entries = [
        person('p1', 0),
        tools('a', 1, [step(1)]),
        event('comment', 'comment:1', 2),
        event('decision', 'decision:1', 3),
        event('decisionOutcome', 'decision-outcome:1', 4),
        event('action', 'action:5', 5),
        event('childResult', 'child-result:1', 6, { childResult: { childThreadId: 'c', state: 'failed' } }),
        event('stackMessage', 'stack:7', 7, { stackMessages: [{ threadId: 'c', name: 'website', direction: 'received', kind: 'question', text: 'Which page?', at: '', seconds: null }] }),
        text('cut', 8, 'Half a rep', { cutOff: true, cutReason: 'stopped' }),
        person('p2', 8),
        text('answer', 9, long),
        event('childResult', 'child-result:2', 10, { childResult: { childThreadId: 'd', state: 'done' } }),
        text('report', 11, long),
    ];
    const folded = fold(entries, { runs: [run('1', 8), run('2', 9), run('3', 11)], ...newestReplies(entries, [run('1', 8), run('2', 9), run('3', 11)]) });

    assert.deepEqual(shape(folded), ['p1', 'steps(a)', 'comment:1', 'decision:1', 'decision-outcome:1', 'action:5', 'child-result:1', 'stack:7', 'cut', 'p2', 'answer:conclusion', 'child-result:2', 'report:conclusion']);
});

test('a reply under 900 characters is never folded', () => {
    const entries = [text('short', 1, 'x'.repeat(899)), person('p', 1), text('long', 2, 'x'.repeat(900)), person('q', 2), text('newest', 3, long)];

    assert.deepEqual(shape(fold(entries, { newestReplyKey: 'newest' })), ['short', 'p', 'long:line', 'q', 'newest:conclusion']);
});

test('keys stay stable when a turn grows', () => {
    const watched = [{ after: 0, until: Infinity }];
    const options = { lastReadSequence: null, watched, isWorking: true, runs: [run('1', 0, { isActive: true })] };
    const first = [text('t1', 1, 'Let me look.'), tools('a', 2, [step(1, 'command', { running: true })])];
    const second = [...first.slice(0, 1), tools('a', 2, [step(1)]), text('t2', 3, 'Found it.')];
    const third = [...second, tools('b', 4, [step(2, 'read', { running: true })])];
    const fourth = [...second, tools('b', 4, [step(2, 'read')]), text('t3', 5, 'Done.')];
    const steps = [first, second, third, fourth].map((entries) => fold(entries, options)).map((folded) => folded.filter((entry) => entry.item.kind === 'steps'));

    assert.deepEqual(steps.map((lines) => lines.map((line) => line.item.key)), [['steps:a'], ['steps:a'], ['steps:a'], ['steps:a']]);
    assert.deepEqual(steps.map(([line]) => line.item.isLive), [true, true, true, true]);
    assert.deepEqual(shape(fold(third, options)), ['t1', 't2', 'steps(a b)'], 'the newest words stay, above the live line, while the next step runs');
    assert.deepEqual(shape(fold(fourth, options)), ['t1', 't3', 'steps(a t2 b)'], 'the live line is the last row while the turn runs');

    const longer = [...fourth.slice(0, -1), text('t3', 5, long, { streaming: true })];
    assert.deepEqual(shape(fold(longer, options)), ['t1', 'steps(a t2 b)', 't3'], 'nothing comes back out of the line when the last words grow long; the streaming reply ends the live line');

    const queued = { ...person('queued', null), pending: true };
    assert.deepEqual(shape(fold([...fourth, queued], options)), ['t1', 't3', 'steps(a t2 b)', 'queued'], 'a queued message stays below the live line');

    const ended = fold(fourth, { ...options, isWorking: false, runs: [run('1', 5)] });
    assert.deepEqual(shape(ended), ['t1', 'steps(a t2 b)', 't3'], 'a turn the person watched keeps its line when it ends');
    assert.equal(ended[1].item.isLive, undefined);
});

test('a running turn is live only until a person or a long reply follows its steps', () => {
    const options = { lastReadSequence: null, watched: [{ after: 0, until: Infinity }], isWorking: true };
    const isLive = (entries) => fold(entries, options).some((entry) => entry.item?.isLive === true);

    assert.equal(isLive([tools('a', 1, [step(1)]), person('queued', null, {})].map((entry) => (entry.type === 'person' ? { ...entry, pending: true } : entry))), true);
    assert.equal(isLive([tools('a', 1, [step(1)]), person('steer', 1)]), false);
    assert.equal(isLive([tools('a', 1, [step(1)]), text('t', 2, long)]), false);
});

test('a helper that still runs keeps its card', () => {
    const entries = [tools('a', 1, [step(1)]), event('agent', 'agent:x', 2, { toolUseId: 'x' }), tools('b', 3, [step(2)]), text('t', 4)];

    assert.deepEqual(shape(fold(entries, { keepShown: new Set(['agent:x']) })), ['steps(a)', 'agent:x', 'steps(b)', 't']);
});

test('a target in a folded item opens it', () => {
    const entries = [text('t1', 1, 'Let me look.'), tools('a', 2, [step(1)]), text('old', 3, long), person('p', 3), text('new', 4, long)];
    const openOf = (key) => fold(entries, { newestReplyKey: 'new', openKeys: new Set([key]) }).flatMap((entry) => (entry.item?.isOpen ? [entry.item.key] : []));

    assert.deepEqual(openOf(keyOfFragment('message-t1')), ['steps:t1']);
    assert.deepEqual(openOf(keyOfFragment('message-old')), ['old']);
    assert.deepEqual(openOf(keyOfFragment('message-new')), ['new']);
    assert.equal(keyOfFragment('walkthrough-2'), null);
    assert.equal(keyOfFragment('agent-a1', [{ cardId: 'agent-a1', toolUseId: 'x' }]), 'agent:x');
});

test('briefs sent together are one line', () => {
    const card = (name, sequence) => event('child', `child:${name}`, sequence);
    const folded = fold([tools('a', 1, [step(1)]), card('web', 2), brief('web', 3), card('docs', 4), brief('docs', 5), text('t', 6), brief('late', 7)], { lastReadSequence: null });

    assert.deepEqual(shape(folded), ['a', 'child:web', 'stack:3', 'child:docs', 't', 'stack:7']);
    assert.deepEqual(folded[2].item.stackMessages.map((message) => message.name), ['web', 'docs']);
});

test('a report and the line about it are one row', () => {
    const result = event('childResult', 'child-result:1', 2, { childResult: { id: 1, childThreadId: 't-web', state: 'done' } });
    const line = event('stackMessage', 'stack:3', 3, { stackMessages: [{ threadId: 't-web', name: 'web', direction: 'received', kind: 'result', text: 'Done', at: '', seconds: 91 }] });
    const folded = fold([result, line, { ...line, item: { ...line.item, key: 'stack:4', sequence: 4 } }]);

    assert.deepEqual(shape(folded), ['child-result:1', 'stack:4']);
    assert.equal(folded[0].item.stackMessages[0].seconds, 91);
});

test('the newest reply and the reply to the newest request are found apart', () => {
    const entries = [person('p1', 0), text('a', 1), person('p2', 1), text('b', 2), text('c', 3), event('childResult', 'r', 4, { childResult: {} }), text('d', 5), { ...person('p3', null), pending: true }];

    assert.deepEqual(newestReplies(entries, [run('1', 1), run('2', 3), run('3', 5)]), { newestReplyKey: 'd', requestReplyKey: 'c' });
    assert.deepEqual(newestReplies([], []), { newestReplyKey: null, requestReplyKey: null });
});

test('a turn is watched from its start, and leaving the tab ends what was watched', () => {
    const started = nextWatched([], { isWorking: true, lastEndedSequence: 10, leftAt: null });
    assert.deepEqual(started, [{ after: 10, until: Infinity }]);
    assert.equal(nextWatched(started, { isWorking: false, lastEndedSequence: 40, leftAt: null }), started, 'the same list while nothing changed');
    assert.deepEqual(nextWatched(started, { isWorking: false, lastEndedSequence: 90, leftAt: 40 }), [{ after: 10, until: 40 }]);
    assert.deepEqual(nextWatched([{ after: 10, until: 40 }], { isWorking: true, lastEndedSequence: 90, leftAt: null }), [{ after: 10, until: 40 }, { after: 90, until: Infinity }]);
});

test('a reply splits after its first paragraph', () => {
    const rest = `<ul>\n<li>${'One. '.repeat(60)}</li>\n</ul>\n<p>End &amp; more.</p>\n`;

    assert.deepEqual(splitReply(`<p>All <strong>three</strong> issues are real.</p>\n${rest}`), { conclusion: '<p>All <strong>three</strong> issues are real.</p>\n', rest });
    assert.equal(splitReply(`<h2>Summary</h2>\n<p>All three issues are real and fixed now.</p>\n${rest}`).conclusion, '<h2>Summary</h2>\n<p>All three issues are real and fixed now.</p>\n');
});

test('a first paragraph that leads into the next block keeps that block', () => {
    const more = `<p>${'Detail. '.repeat(60)}</p>`;

    assert.equal(splitReply(`<p>The fix needs changes in two repositories:</p><ul><li>app</li><li>docs</li></ul>${more}`).rest, more);
    assert.equal(splitReply(`<p>Done.</p><p>The mobile app shows a clear message.</p>${more}`).rest, more);
});

test('a reply with nothing worth hiding does not split', () => {
    assert.equal(splitReply('<p>Only this.</p>'), null);
    assert.equal(splitReply(`<p>${'A sentence. '.repeat(20)}</p><p>One more line.</p>`), null);
    assert.equal(splitReply(''), null);
    assert.equal(splitReply('<p>Broken <b>markup</p>'.repeat(40)), null);
});

test('a split never cuts through a nested or an empty element', () => {
    const first = '<div class="table"><div><table><tr><td>a<br>b</td></tr></table></div></div><hr>';
    const split = splitReply(`${first}<p>${'Detail. '.repeat(60)}</p>`);

    assert.equal(split.conclusion + split.rest, `${first}<p>${'Detail. '.repeat(60)}</p>`);
    assert.ok(split.conclusion.startsWith('<div class="table"><div><table><tr><td>a<br>b</td></tr></table></div></div>'));
});
