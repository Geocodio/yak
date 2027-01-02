import assert from 'node:assert/strict';
import { test } from 'node:test';
import { actionSentence } from './actionSentence.ts';

const person = (firstName) => ({ id: 3, name: `${firstName} Example`, firstName, initials: 'XX', avatarUrl: null, colour: null });
const actor = { id: 2, name: 'Priya Nair', firstName: 'Priya', initials: 'PN', avatarUrl: null, colour: 1 };
const line = (kind, forPerson) => `${actor.firstName} ${actionSentence({ kind, actor, forPerson, text: null })}`;

const expected = {
    'turn.stopped': ['Priya stopped Yak', 'Priya stopped Yak', 'Priya stopped Yak'],
    'queue.removed': ["Priya removed a waiting request", "Priya removed Jonas's waiting request", "Priya removed Lars's waiting request"],
    'queue.steered': ['Priya added a waiting request to the current work', "Priya added Jonas's waiting request to the current work", "Priya added Lars's waiting request to the current work"],
    'queue.resumed': ['Priya resumed the queue', 'Priya resumed the queue', 'Priya resumed the queue'],
    'queue.reordered': ['Priya moved a request up the queue', "Priya moved Jonas's request up the queue", "Priya moved Lars's request up the queue"],
    'queue.queued': ['Priya moved a request back to the queue', "Priya moved Jonas's request back to the queue", "Priya moved Lars's request back to the queue"],
};

for (const [kind, [none, jonas, lars]] of Object.entries(expected)) {
    test(`${kind} sentences`, () => {
        assert.equal(line(kind, null), none);
        assert.equal(line(kind, person('Jonas')), jonas);
        assert.equal(line(kind, person('Lars')), lars);
    });
}

test('a change of owner names the new one', () => {
    assert.equal(line('thread.owner_changed', person('Jonas')), 'Priya made Jonas the owner of this thread');
});

test('plan and checklist sentences name the part or the line', () => {
    const planLine = (kind, text) => `${actor.firstName} ${actionSentence({ kind, actor, forPerson: null, text })}`;

    assert.equal(planLine('plan.started', null), 'Priya started the plan');
    assert.equal(planLine('plan.part_changed', 'Website'), 'Priya changed Website in the plan');
    assert.equal(planLine('plan.part_left_out', 'Website'), 'Priya left Website out of the plan');
    assert.equal(planLine('plan.part_retried', 'Website'), 'Priya started Website again');
    assert.equal(planLine('checklist.ticked', 'Read the diff'), 'Priya checked “Read the diff”');
    assert.equal(planLine('checklist.cleared', 'Read the diff'), 'Priya unchecked “Read the diff”');
});

test('a question sentence names who asked and who was asked', () => {
    const questionLine = (kind, text, forPerson) => `${actor.firstName} ${actionSentence({ kind, actor, forPerson, text })}`;

    assert.equal(questionLine('question.answered', 'Website', null), "Priya answered Website's question");
    assert.equal(questionLine('question.answered', 'Website', person('Jonas')), "Priya answered Website's question for Jonas");
    assert.equal(questionLine('question.put_away', 'Website', person('Jonas')), "Priya put away Website's question for Jonas without an answer");
    assert.equal(questionLine('question.put_away', null, null), "Priya put away Yak's question without an answer");
});

test('stack.limit 0 reads as as many as fit', () => {
    assert.equal(actionSentence({ kind: 'stack.limit', actor, forPerson: null, text: '0' }), 'set the sub-threads at once to as many as fit');
    assert.equal(actionSentence({ kind: 'stack.limit', actor, forPerson: null, text: '3' }), 'set the sub-threads at once to 3');
});

test('tool action sentences', () => {
    const lineOf = (kind, text = null) => `${actor.firstName} ${actionSentence({ kind, actor, forPerson: null, text })}`;

    assert.equal(lineOf('review.requested'), 'Priya asked for a check');
    assert.equal(lineOf('walkthrough.requested'), 'Priya asked for a walkthrough');
    assert.equal(lineOf('ci.fix_requested'), 'Priya asked Yak to fix CI');
    assert.equal(lineOf('conflicts.fix_requested'), 'Priya asked Yak to fix the merge conflicts');
    assert.equal(lineOf('conflicts.found', 'release/2'), 'Priya found merge conflicts with release/2');
    assert.equal(lineOf('changes.lost', 'runner-1'), 'Priya lost the changes that were not pushed, which were on runner-1');
    assert.equal(lineOf('merge.continued', 'the settings page'), 'Priya continues after the merge: the settings page');
    assert.equal(lineOf('preview.requested'), 'Priya asked for a preview');
    assert.equal(lineOf('refresh.requested'), 'Priya asked for a refresh');
    assert.equal(lineOf('message.sent'), 'Priya sent a message');
    assert.equal(lineOf('thread.closed'), 'Priya closed this thread');
    assert.equal(lineOf('decision.chosen', 'Option B'), 'Priya chose Option B');
    assert.equal(lineOf('automation.run'), 'Priya ran an automation');
});

test('a project sentence names the project, the ticket that moved the thread and the file', () => {
    const projectLine = (kind, text, from = undefined) => actionSentence({ kind, actor, forPerson: null, text, from });

    assert.equal(projectLine('project.moved', 'Checkout'), 'moved this thread to Checkout');
    assert.equal(projectLine('project.left', 'Checkout'), 'took this thread out of Checkout');
    assert.equal(projectLine('project.made', 'Checkout'), 'made this thread the project Checkout');
    assert.equal(projectLine('project.followed', 'Checkout', 'WEB-12'), 'moved this thread to Checkout, where WEB-12 is in Linear');
    assert.equal(projectLine('project.unfollowed', 'Checkout', 'WEB-12'), 'took this thread out of Checkout, because WEB-12 left it in Linear');
    assert.equal(projectLine('project.file-kept-both', 'sketch 2.html', 'Checkout'), 'kept both versions, because another thread changed the file too. This one is sketch 2.html in Checkout');
});

test('a rename says both names', () => {
    assert.equal(actionSentence({ kind: 'thread.renamed', actor, forPerson: null, from: 'Usage export', text: 'Export usage as CSV' }), 'renamed this thread from “Usage export” to “Export usage as CSV”');
});

test('a switch of the Claude account names both accounts, and a new conversation says what stays', () => {
    const switched = (from, text) => actionSentence({ kind: 'account.switched', actor, forPerson: null, from, text });

    assert.equal(switched("Jane's account", 'Yak Acme'), "switched this thread from Jane's account to Yak Acme");
    assert.equal(switched("Jane's account", "Jane's account"), 'switched this thread to another of their Claude accounts');
    assert.match(actionSentence({ kind: 'account.started_over', actor, forPerson: null, text: 'Yak Acme' }), /^started a new conversation on Yak Acme with a copy of the last messages/);
});
