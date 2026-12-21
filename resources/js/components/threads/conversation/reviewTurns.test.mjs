import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reviewTurnsOf } from './reviewTurns.ts';

const fixTurn = (id, sentAt) => ({ id, text: 'Fix the review feedback on #214', intent: 'address_review', authorName: 'Yak', sentAt });
const posted = (at) => ({ kind: 'review_posted', at, pullRequest: { number: 214 } });
const plan = { runId: 5, isRunning: true, pullRequests: [{ number: 214 }], items: [{ status: 'fixed', authorLogin: null }, { status: 'fixing', authorLogin: 'priya-shah' }] };

test('a fix turn says its round and how far it is', () => {
    const turn = reviewTurnsOf([fixTurn('a', '2026-03-02T09:10:00Z')], [posted('2026-03-02T09:00:00Z')], { plan, rounds: [] }, []).get('a');

    assert.equal(turn.round, 1);
    assert.deepEqual(turn.steps, [{ text: '2 items, 1 from priya-shah', isRunning: false }, { text: 'Fixing 2 of 2', isRunning: true }]);
    assert.deepEqual(turn.claims, ['plan-5']);
});

test('a running turn never says it fixed nothing', () => {
    const steps = (isRunning, ...states) => reviewTurnsOf([fixTurn('a', '2026-03-02T09:10:00Z')], [], { plan: { ...plan, isRunning, items: states.map((status) => ({ status, authorLogin: null })) }, rounds: [] }, []).get('a').steps.map((step) => step.text);

    assert.deepEqual(steps(true, 'queued', 'queued'), ['2 items', 'Fixing 1 of 2']);
    assert.deepEqual(steps(true, 'fixed', 'handled'), ['2 items', 'Fixing 2 of 2']);
    assert.deepEqual(steps(false, 'fixed', 'handled'), ['2 items', 'Fixed 1']);
    assert.deepEqual(steps(false, 'handled'), ['1 item', 'No changes']);
});

test('an earlier fix turn keeps its own result, and the plan belongs to the last one', () => {
    const turns = reviewTurnsOf(
        [fixTurn('a', '2026-03-02T09:10:00Z'), fixTurn('b', '2026-03-02T09:30:00Z')],
        [posted('2026-03-02T09:00:00Z'), posted('2026-03-02T09:20:00Z')],
        { plan, rounds: [{ id: 3, at: '2026-03-02T09:15:00Z', fixed: 4, pullRequest: { number: 214 } }] },
        [],
    );

    assert.deepEqual(turns.get('a').steps.map((step) => step.text), ['Fixed 4', 'Checked the fixes']);
    assert.deepEqual(turns.get('a').claims, ['round-3']);
    assert.equal(turns.get('b').round, 2);
    assert.deepEqual(turns.get('b').claims, ['plan-5']);
});

test("a person's own request is not a review turn", () => {
    assert.equal(reviewTurnsOf([{ ...fixTurn('a', '2026-03-02T09:10:00Z'), authorName: 'Jane Cooper' }], [], undefined, []).size, 0);
});
