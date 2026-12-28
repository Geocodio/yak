import assert from 'node:assert/strict';
import { test } from 'node:test';
import { actionOf, excerptFromPatch, focusOf, groupsOf, hasBar, itemOf, itemView, keepFixing, nextOpenStep, notFixedItems, notFixedReason, pressed, tabBadgeOf } from './reviewTab.ts';

const item = (key, state, extra = {}) => ({ key, state, request: null, choice: null, reply: null, sha: null, stepId: null, question: null, tries: [], earlierKeys: [], foundIn: { kind: 'round', round: 1 }, ...extra });
const status = (key, tone, extra = {}) => ({ key, tone, at: null, reason: null, blockers: [], hasOpenQuestion: false, stop: null, ...extra, counts: { done: 0, total: 0, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 1, retries: 0, asked: 0, ...extra.counts } });
const view = (shown, items = [], review = {}) => ({ status: shown, tab: { items }, review: { isPrimary: true, canReviewOnce: false, reviewOnce: null, ...review } });
const choice = { label: 'ISO 8601', reason: 'Sorts as text', options: [{ label: 'Local date', description: '' }] };
const NOW = Date.parse('2026-03-02T09:30:00Z');

test('the list has the questions, what needs the person, the work in its order, the choices and the rest', () => {
    const items = [item('done', 'confirmed'), item('next', 'queued'), item('fixed', 'fixed'), item('fixing', 'fixing'), item('ask', 'decide'), item('failed', 'held'), item('chosen', 'confirmed', { choice }), item('no', 'wont_fix')];

    assert.deepEqual(groupsOf(items, status('fixing', 'work')).map((group) => [group.title, group.items.map((entry) => entry.key)]), [
        ['Questions', ['ask']],
        ['Needs you', ['failed']],
        ['In progress', ['fixing', 'next', 'fixed']],
        ["Yak's choices", ['chosen']],
        ['Done', ['done', 'no']],
    ]);
});

test('open items are named as not fixed while Yak does not work on them', () => {
    assert.equal(groupsOf([item('a', 'open')], status('blocked', 'you'))[0].title, 'Not fixed');
    assert.equal(groupsOf([item('a', 'open'), item('b', 'fixed')], status('paused', 'you'))[0].title, 'Not finished');
    assert.equal(itemView(item('a', 'open'), status('fixing', 'work')).word, 'Next');
});

test("a teammate's comment is done once Yak replied with the commit", () => {
    const fixed = item('a', 'fixed', { source: 'teammate' });

    assert.equal(itemView(fixed, status('checking', 'work')).group, 'progress');
    assert.equal(itemView({ ...fixed, reply: { status: 'posted' } }, status('ready', 'good')).group, 'done');
});

test('a press shows at once, and undo takes it back', () => {
    const open = item('a', 'open');
    const queued = { ...open, ...pressed(open, 'fix', null, 'Jane Cooper') };

    assert.equal(itemView(queued, status('blocked', 'you')).word, 'Queued');
    assert.deepEqual(queued.request, { kind: 'fix', option: null, byName: 'Jane Cooper', canUndo: true });
    assert.equal(pressed(queued, 'undo', null, '').request, null);
    assert.equal(pressed(item('b', 'held'), 'retry', null, '').request.kind, 'fix');
    assert.equal(pressed(item('b', 'confirmed'), 'option', 'Local date', '').request.option, 'Local date');
    assert.equal(pressed(open, 'dismiss', null, '').state, 'wont_fix');
});

test('a reply that waits for a person needs the person', () => {
    assert.equal(itemView(item('a', 'wont_fix', { source: 'teammate', reply: { body: 'No', status: 'ready' } }), status('reply', 'you')).group, 'needs_you');
    assert.equal(itemView(item('a', 'wont_fix', { reply: { body: 'No', status: 'posted' } }), status('reviewed', 'good')).group, 'done');
});

test('each status has at most one action', () => {
    const question = item('ask', 'decide');
    const label = (shown, items, review) => actionOf(view(shown, items, review), NOW)?.label ?? null;

    assert.equal(label(status('fixing', 'work'), [question]), null);
    assert.equal(label(status('fixing', 'work', { hasOpenQuestion: true }), [question]), 'Answer');
    assert.equal(label(status('needs_you', 'you'), [question]), 'Answer');
    assert.equal(label(status('needs_you', 'you'), [item('failed', 'held')]), 'Open');
    assert.equal(label(status('needs_you', 'you', { stop: { reason: 'returned', count: 2 } }), [item('a', 'open')]), 'Try again');
    assert.equal(label(status('needs_you', 'you', { stop: { reason: 'rounds', count: 2 } }), [item('a', 'open')]), 'Keep fixing');
    assert.equal(label(status('needs_you', 'you', { stop: { reason: 'rounds', count: 2 } }), [question]), 'Answer');
    assert.equal(label(status('blocked', 'you', { counts: { toFix: 4 } })), 'Fix all 4');
    assert.equal(label(status('blocked', 'you', { reason: 'Yak cannot push', counts: { toFix: 4 } })), null);
    assert.equal(label(status('failed', 'you')), 'Retry');
    assert.equal(label(status('unreviewed_commits', 'idle')), 'Review now');
    assert.equal(label(status('reviewed', 'good')), null);
    assert.equal(actionOf(view(status('ready', 'good')), NOW).kind, 'merge');
});

test('beside a question, the items Yak stopped at have their own button', () => {
    const stop = { reason: 'rounds', count: 2, rounds: 3 };
    const items = [item('failed', 'held'), item('ask', 'decide')];

    assert.deepEqual(keepFixing(view(status('needs_you', 'you', { stop }), items)), { kind: 'loop', label: 'Keep fixing', action: 'fix_all', isDisabled: false });
    assert.equal(keepFixing(view(status('needs_you', 'you'), items)), null);
    assert.equal(keepFixing(view(status('needs_you', 'you', { stop }), items, { isPrimary: false })), null);
    assert.equal(actionOf(view(status('needs_you', 'you', { stop }), items), NOW).label, 'Answer');
});

test('a question in a sub-thread is answered there, and a counted question never leaves two buttons to go on', () => {
    const stop = { reason: 'rounds', count: 2, rounds: 3 };
    const question = item('ask', 'decide', { question: { text: 'Which name?', threadId: 'thread02' } });

    assert.deepEqual(actionOf(view(status('needs_you', 'you', { stop }), [question]), NOW), { kind: 'thread', label: 'Answer', threadId: 'thread02' });
    assert.equal(actionOf(view(status('needs_you', 'you', { stop, counts: { questions: 1 } }), [item('a', 'open')]), NOW), null);
});

test('an item that is not fixed says what happened to it', () => {
    const tried = (outcome, extra = {}) => ({ round: 1, outcome, what: null, sha: null, commitUrl: null, review: null, ...extra });
    const reason = (tries, foundIn = { kind: 'round', round: 1 }) => notFixedReason({ tries, foundIn });

    assert.equal(reason([]), 'Not tried yet.');
    assert.equal(reason([], { kind: 'round', round: 3 }), 'New in round 3. Not tried yet.');
    assert.equal(reason([], { kind: 'deep', round: 1 }), 'Found by the deep review. Not tried yet.');
    assert.equal(reason([tried('fixed'), tried('fixed', { review: 'It also changes the stored name.' })]), 'Fixed twice. It also changes the stored name.');
    assert.equal(reason([tried('fixed')]), 'Fixed once. The review found it again.');
    assert.equal(reason([tried('failed', { what: 'The import test failed.' })]), 'The import test failed.');
    assert.equal(reason([tried('not_pushed')]), 'The fix is not on GitHub.');
});

test('only a stop has items that are not fixed, and an earlier key finds the item', () => {
    const items = [item('a', 'open', { earlierKeys: ['old'] }), item('b', 'held'), item('c', 'fixed'), item('d', 'open', { request: { kind: 'fix' } })];

    assert.deepEqual(notFixedItems(view(status('needs_you', 'you', { stop: { reason: 'rounds', count: 2, rounds: 3 } }), items)).map(({ key }) => key), ['a', 'b']);
    assert.deepEqual(notFixedItems(view(status('fixing', 'work'), items)), []);
    assert.equal(itemOf(items, 'old').key, 'a');
    assert.equal(itemOf(items, 'gone'), undefined);
});

test('a finished review offers what clears the first blocker', () => {
    const action = (kind, { people = {}, ...review } = {}) => actionOf(view(status('reviewed', 'you', { blockers: [{ kind, name: 'Priya' }, { kind: 'approval', name: null }], people: { canAssign: true, isAsked: true, ...people } }), [], review), NOW);

    assert.deepEqual(action('approval'), { kind: 'assign', label: 'Assign' });
    assert.equal(action('approval', { people: { canAssign: false } }).kind, 'github');
    assert.deepEqual(action('teammate'), { kind: 'assign', label: 'Change' });
    assert.equal(action('checks', { canAskToFix: true }).kind, 'ask_to_fix');
    assert.equal(action('conflict', { canAskToFix: false }), null);
    assert.equal(action('draft').action, 'ready');
    assert.equal(action('behind').action, 'update-branch');
    assert.equal(action('github').kind, 'github');
    assert.equal(action('checks_running'), null);
});

test('a pull request that a person can unblock leads before one that Yak works on', () => {
    const blocked = view(status('reviewed', 'you', { blockers: [{ kind: 'approval', name: null }] }));
    const working = view(status('fixing', 'work'));

    assert.equal(focusOf([working, blocked]), blocked);
});

test('a thread that does not own the pull request can merge it, but not steer its review', () => {
    const action = (shown) => actionOf(view(shown, [], { isPrimary: false }), NOW);

    for (const key of ['blocked', 'paused', 'failed', 'unreviewed_commits', 'not_reviewed']) {
        assert.equal(action(status(key, 'you')), null);
    }

    assert.equal(action(status('ready', 'good')).kind, 'merge');
});

test('what waits in another thread gives this one no badge', () => {
    const asking = (reason) => view(status('needs_you', 'you', { reason, counts: { questions: 1 } }));

    assert.deepEqual(tabBadgeOf([asking(null)]), { kind: 'count', count: 1 });
    assert.equal(tabBadgeOf([asking('In another thread')]), null);
});

test('Continue waits for the usage limit to reset', () => {
    assert.equal(actionOf(view(status('paused', 'you', { at: '2026-03-02T10:00:00Z' })), NOW).isDisabled, true);
    assert.equal(actionOf(view(status('paused', 'you', { at: '2026-03-02T09:00:00Z' })), NOW).isDisabled, false);
});

test('on a thread with several pull requests the one that needs the person leads', () => {
    const working = view(status('fixing', 'work'));
    const asking = view(status('needs_you', 'you', { counts: { questions: 2 } }));

    assert.equal(focusOf([working, asking]), asking);
    assert.equal(focusOf([]), null);
    assert.deepEqual(tabBadgeOf([working, asking]), { kind: 'count', count: 2 });
    assert.deepEqual(tabBadgeOf([view(status('failed', 'you'))]), { kind: 'alert' });
    assert.deepEqual(tabBadgeOf([view(status('ready', 'good'))]), { kind: 'ready' });
    assert.equal(tabBadgeOf([working]), null);
});

test('a merged pull request and one without reviews have no bar', () => {
    assert.equal(hasBar(view(status('merged', 'idle'))), false);
    assert.equal(hasBar(view(status('off', 'idle'))), false);
    assert.equal(hasBar(view(status('not_reviewed', 'idle'))), true);
});

test('after the last question comes the first one still open', () => {
    const steps = [{ id: 'a', isSent: false }, { id: 'b', isSent: true }, { id: 'c', isSent: false }];

    assert.equal(nextOpenStep(steps, 'a').id, 'c');
    assert.equal(nextOpenStep(steps, 'c').id, 'a');
    assert.equal(nextOpenStep([{ id: 'a', isSent: false }], 'a'), null);
});

test('reads a few lines of the new side of a patch around a line', () => {
    const patch = '@@ -18,4 +18,4 @@\n     public function filename(): string\n     {\n-        return "x";\n+        return \'usage.csv\';\n     }';

    assert.deepEqual(excerptFromPatch(patch, 20, 1), [
        { number: 19, text: '    {', isAdded: false },
        { number: 20, text: "        return 'usage.csv';", isAdded: true },
        { number: 21, text: '    }', isAdded: false },
    ]);
    assert.equal(excerptFromPatch(patch, 90), null);
    assert.equal(excerptFromPatch(null, 20), null);
});
