import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reviewTurnsOf } from './reviewTurns.ts';

const fixTurn = (id, sentAt) => ({ id, text: 'Fix the review feedback on #214', intent: 'address_review', authorName: 'Yak', sentAt });
const posted = (at, round = 1) => ({ kind: 'review_posted', at, round, pullRequest: { number: 214 } });
const plan = { runId: 5, isRunning: true, pullRequests: [{ number: 214 }], items: [{ status: 'fixed', authorLogin: null }, { status: 'fixing', authorLogin: 'priya-shah' }] };

test('a fix turn says its round and how far it is', () => {
    const turn = reviewTurnsOf([fixTurn('a', '2026-03-02T09:10:00Z')], [posted('2026-03-02T09:00:00Z')], { plan, rounds: [] }, []).get('a');

    assert.equal(turn.round, 1);
    assert.deepEqual(turn.steps, [{ text: '2 items, 1 from priya-shah', isRunning: false }, { text: 'Fixing 2 of 2', isRunning: true }]);
    assert.deepEqual(turn.claims, ['plan-5']);
});

test('a running turn has its steps, a finished one what it did', () => {
    const turnOf = (isRunning, ...states) => reviewTurnsOf([fixTurn('a', '2026-03-02T09:10:00Z')], [], { plan: { ...plan, isRunning, items: states.map((status) => ({ status, authorLogin: null })) }, rounds: [] }, []).get('a');
    const steps = (...given) => turnOf(...given).steps.map((step) => step.text);

    assert.deepEqual(steps(true, 'queued', 'queued'), ['2 items', 'Fixing 1 of 2']);
    assert.deepEqual(steps(true, 'fixed', 'handled'), ['2 items', 'Fixing 2 of 2']);
    assert.equal(turnOf(true, 'fixed', 'handled').result, null);
    assert.deepEqual(steps(false, 'fixed', 'handled'), []);
    assert.equal(turnOf(false, 'fixed', 'handled').result, '1 fixed, 1 already fixed');
    assert.equal(turnOf(false, 'wont_fix').result, 'No changes');
});

test('an earlier fix turn keeps its own result, and the plan belongs to the last one', () => {
    const turns = reviewTurnsOf(
        [fixTurn('a', '2026-03-02T09:10:00Z'), fixTurn('b', '2026-03-02T09:30:00Z')],
        [posted('2026-03-02T09:00:00Z'), posted('2026-03-02T09:20:00Z', 12)],
        { plan, rounds: [{ id: 3, at: '2026-03-02T09:15:00Z', fixed: 4, alreadyFixed: 3, pullRequest: { number: 214 } }] },
        [],
    );

    assert.deepEqual([turns.get('a').result, turns.get('a').steps], ['4 fixed, 3 already fixed', []]);
    assert.deepEqual(turns.get('a').claims, ['round-3']);
    assert.equal(turns.get('b').round, 12);
    assert.deepEqual(turns.get('b').claims, ['plan-5']);
});

test("a person's own request is not a review turn", () => {
    assert.equal(reviewTurnsOf([{ ...fixTurn('a', '2026-03-02T09:10:00Z'), authorName: 'Jane Cooper' }], [], undefined, []).size, 0);
});

test('the message Yak sends now and the former one both start a fix turn', () => {
    ['Fix the feedback on #214', 'Fix the review feedback on #214'].forEach((text) => {
        assert.equal(reviewTurnsOf([{ ...fixTurn('a', '2026-03-02T09:10:00Z'), text }], [], { plan, rounds: [] }, []).get('a').number, 214, text);
    });
});
