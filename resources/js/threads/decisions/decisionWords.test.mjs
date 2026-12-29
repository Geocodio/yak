import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answeredLabel, askStatus, raisedByLabel, showsVariantsFor, variantsHead, choiceLabel, clashTitle, openDecisionOf, outcomeSentence, preferenceLabel, variantFiles, variantTitle, waitingDesign, isVariantShown, withdrawnLabel, isOfferedDesign } from './decisionWords.ts';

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

test('the card says who raised it: a person by first name, else Yak', () => {
    assert.equal(raisedByLabel(decision({ raisedBy: sam })), 'Raised by Sam');
    assert.equal(raisedByLabel(decision()), 'Yak raised this');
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

const choice = (changes = {}) =>
    decision({ kind: 'choice', state: 'variants', titles: { a: 'One long page', b: 'Three short steps' }, reason: 'Which invite page do you like more?', file: { artifactId: 'a1', fileName: 'one.html' }, variants: { a: 'one.html', b: 'three.html' }, ...changes });

test('a choice asks its question and names its pages', () => {
    assert.equal(variantsHead(choice()), 'Which invite page do you like more?');
    assert.equal(variantsHead(decision()), '2 variants of board.html');
    assert.equal(variantTitle(choice(), 'b'), 'Three short steps');
});

test('either page of a choice opens both, until one is picked', () => {
    assert.equal(showsVariantsFor(choice(), { id: 'x', name: 'three.html' }), true);
    assert.equal(showsVariantsFor(choice({ state: 'settled' }), { id: 'x', name: 'three.html' }), false);
    assert.equal(showsVariantsFor(decision({ kind: 'conflict', state: 'variants' }), { id: 'x', name: 'board.variant-b.html' }), false);
    assert.equal(showsVariantsFor(decision({ kind: 'conflict', state: 'variants' }), { id: 'a1', name: 'board.html' }), true);
});

test('the pick of a choice names the page, and the person only once the work is shared', () => {
    assert.deepEqual(outcomeSentence(choice({ pick: 'b', pickedBy: sam }), false), { text: 'Picked B: Three short steps.', viewVariant: 'a' });
    assert.deepEqual(outcomeSentence(choice({ pick: 'a', pickedBy: sam })), { text: 'Sam picked A: One long page.', viewVariant: 'b' });
    assert.deepEqual(outcomeSentence(choice({ pick: 'mix', mixText: 'A with the steps of B', pickedBy: sam }), false), { text: 'Asked for a mix: “A with the steps of B”.', viewVariant: null });
});

test('a file of a waiting choice has a letter and a title, any other file has none', () => {
    const waiting = decision({ kind: 'choice', state: 'variants', titles: { a: 'One list', b: 'Five areas' }, variants: { a: 'one.html', b: 'five.html' } });

    assert.deepEqual([waitingDesign([waiting], 'one.html')?.variant, waitingDesign([waiting], 'one.html')?.title], ['a', 'One list']);
    assert.deepEqual([waitingDesign([waiting], 'five.html')?.variant, waitingDesign([waiting], 'five.html')?.title], ['b', 'Five areas']);
    assert.equal(waitingDesign([waiting], 'report.html'), null);
    assert.equal(waitingDesign([{ ...waiting, state: 'settled' }], 'one.html'), null);
});

test('a file stays an offered design after the pick', () => {
    const settled = decision({ kind: 'choice', state: 'settled', variants: { a: 'one.html', b: 'five.html' } });

    assert.equal(isOfferedDesign([settled], 'five.html'), true);
    assert.equal(isOfferedDesign([settled], 'report.html'), false);
    assert.equal(isOfferedDesign([], 'one.html'), false);
});

test('a variant is on screen by itself or next to the other one, and only for its own decision', () => {
    assert.equal(isVariantShown({ decisionId: 7, segment: 'both' }, 7, 'b'), true);
    assert.equal(isVariantShown({ decisionId: 7, segment: 'a' }, 7, 'b'), false);
    assert.equal(isVariantShown({ decisionId: 8, segment: 'both' }, 7, 'a'), false);
    assert.equal(isVariantShown(null, 7, 'a'), false);
});
