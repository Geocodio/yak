import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answeredLabel, askStatus, raisedByLabel, choiceLabel, clashTitle, openDecisionOf, outcomeSentence, preferenceLabel, variantFiles, variantTitle, withdrawnLabel } from './decisionWords.ts';

const person = (firstName, id) => ({ id, name: `${firstName} Example`, firstName, initials: firstName[0], avatarUrl: null, colour: id });
const priya = person('Priya', 1);
const jonas = person('Jonas', 2);
const sam = person('Sam', 3);

const decision = (changes = {}) => ({
    id: 7,
    state: 'open',
    raisedBy: null,
    first: { person: priya, text: 'Sort each stage by next step', isDone: true, version: 4 },
    second: { person: jonas, text: 'Group the board by owner' },
    reason: 'Owner columns replace the stage columns.',
    outputKind: 'shared_file',
    file: { artifactId: 'a1', fileName: 'board.html' },
    variants: { a: 'board.variant-a.html', b: 'board.variant-b.html' },
    choice: null,
    decidedBy: null,
    decidedAt: null,
    preferences: [],
    pick: null,
    mixText: null,
    pickedBy: null,
    pickedAt: null,
    ...changes,
});

test('the head names the second person first and the first person second', () => {
    assert.equal(clashTitle(decision()), "Jonas's request would undo Priya's");
});

test('the card says who raised it: a person by first name, else Claude', () => {
    assert.equal(raisedByLabel(decision({ raisedBy: sam })), 'Raised by Sam');
    assert.equal(raisedByLabel(decision()), 'Claude raised this');
});

test('the buttons use the spec words', () => {
    assert.equal(choiceLabel(decision(), 'both'), 'Build both');
    assert.equal(choiceLabel(decision(), 'second'), "Jonas's first");
    assert.equal(choiceLabel(decision(), 'first'), "Priya's first");
});

test('the status of each ask', () => {
    assert.equal(askStatus(decision(), 'first'), 'Done in v4.');
    assert.equal(askStatus(decision({ first: { ...decision().first, version: null } }), 'first'), 'Done.');
    assert.equal(askStatus(decision({ first: { ...decision().first, isDone: false, version: null } }), 'first'), 'In progress.');
    assert.equal(askStatus(decision(), 'second'), 'Waiting.');
});

test('an answered card says what was chosen, an open one nothing', () => {
    assert.equal(answeredLabel(decision()), null);
    assert.equal(answeredLabel(decision({ choice: 'both' })), 'chose Build both');
    assert.equal(answeredLabel(decision({ choice: 'second' })), "chose Jonas's first");
    assert.equal(answeredLabel(decision({ choice: 'first' })), "chose Priya's first");
});

test('the outcome line for a pick of A, of B and for a mix', () => {
    assert.equal(outcomeSentence(decision()), null);
    assert.deepEqual(outcomeSentence(decision({ pick: 'b', pickedBy: sam })), { text: "Sam picked B. Variant A stays in the file's history.", viewVariant: 'a' });
    assert.deepEqual(outcomeSentence(decision({ pick: 'a', pickedBy: sam })), { text: "Sam picked A. Variant B stays in the file's history.", viewVariant: 'b' });
    assert.deepEqual(outcomeSentence(decision({ pick: 'mix', mixText: 'B, plus the next-step order from A', pickedBy: sam })), {
        text: "Sam asked for a mix: “B, plus the next-step order from A”. Both variants stay in the file's history.",
        viewVariant: null,
    });
});

test('a preference is a name, never a count', () => {
    assert.equal(preferenceLabel(priya, 'b', 'card'), 'Priya prefers B');
    assert.equal(preferenceLabel(priya, 'b', 'pane'), 'Priya');
});

test('the variant files are found by name and missing ones are null', () => {
    const file = (name) => ({ id: name, name });
    assert.deepEqual(variantFiles(decision(), [file('board.html'), file('board.variant-b.html')]), { a: null, b: file('board.variant-b.html') });
    assert.deepEqual(variantFiles(decision({ variants: null }), [file('board.html')]), { a: null, b: null });
});

test('only an unsettled decision is open', () => {
    assert.equal(openDecisionOf([decision({ state: 'settled' })]), null);
    assert.equal(openDecisionOf([decision({ state: 'settled', id: 1 }), decision({ state: 'variants', id: 2 })]).id, 2);
});

test('a long request is cut to one short line', () => {
    assert.equal(variantTitle(decision({ second: { person: jonas, text: 'x'.repeat(100) } }), 'b').length, 80);
});

test('withdrawnLabel names the person who took the decision back', () => {
    assert.equal(withdrawnLabel(decision({ state: 'withdrawn', withdrawnBy: priya })), 'Withdrawn by Priya');
    assert.equal(withdrawnLabel(decision({ state: 'withdrawn', withdrawnBy: null })), 'Withdrawn');
    assert.equal(withdrawnLabel(decision()), null);
});
