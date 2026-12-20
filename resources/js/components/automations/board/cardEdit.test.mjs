import assert from 'node:assert/strict';
import test from 'node:test';
import { GUARDRAIL_ROWS, boxRequest, cardDiff, changesOf, clampLimit, isRowCustomized, payloadOf, resetRows, withGuardrail, withRepositoryLimit } from './cardEdit.ts';

const card = { prompt: 'Find it.', trigger: 'time', schedule: { every: 'weekday', at: '06:00' }, timezone: 'UTC', eventTrigger: null, repositoryMode: 'one', repositories: ['acme/app'], repositoryNotes: {}, startMode: 'draft', outcomes: {}, steps: [], tell: [{ id: 3, name: 'Jane Cooper' }], allowedWrites: [], dailyLimit: 4 };
const guardrails = { values: { open_at_once: 6, merge_rate_closed: 3, merge_rate_window: 5 }, defaults: { open_at_once: 5, merge_rate_closed: 3, merge_rate_window: 5, same_work_days: 30 }, ceilings: { open_at_once: 15 }, overrides: { open_at_once: 6 }, repositoryLimits: { 'acme/app': { runs_per_day: 2 } }, customized: ['open_at_once'], prBudgets: {} };

test('only what differs from the saved card is sent', () => {
    const changes = changesOf(card, guardrails, { prompt: 'Find it.', startMode: 'by_itself', tellUserIds: [3], dailyLimit: 6 });
    assert.deepEqual(changes, { startMode: 'by_itself', dailyLimit: 6 });
});

test('nothing changed gives an empty save', () => {
    assert.deepEqual(changesOf(card, guardrails, { guardrails: { open_at_once: 6 } }), {});
});

test('the new multi word fields are sent under both spellings, the old ones as they are', () => {
    assert.deepEqual(payloadOf({ startMode: 'never', dailyLimit: 2 }), { startMode: 'never', start_mode: 'never', dailyLimit: 2 });
});

test('a limit that goes back to the team default is no override any more', () => {
    assert.deepEqual(withGuardrail(guardrails, { open_at_once: 6 }, 'open_at_once', 5), {});
    assert.deepEqual(withGuardrail(guardrails, {}, 'same_work_days', 10), { same_work_days: 10 });
});

test('a row is customized when any of its values differs from the team default', () => {
    assert.equal(isRowCustomized(guardrails, { open_at_once: 6 }, GUARDRAIL_ROWS.open_at_once), true);
    assert.equal(isRowCustomized(guardrails, {}, GUARDRAIL_ROWS.merge_rate), false);
    assert.equal(isRowCustomized(guardrails, { merge_rate_window: 4 }, GUARDRAIL_ROWS.merge_rate), true);
});

test('reset takes the keys of the rows out of the overrides', () => {
    assert.deepEqual(resetRows({ open_at_once: 6, same_work_days: 10, merge_rate_closed: 2 }, [GUARDRAIL_ROWS.open_at_once, GUARDRAIL_ROWS.merge_rate]), { same_work_days: 10 });
});

test('a typed limit is a whole number between 1 and its ceiling', () => {
    assert.equal(clampLimit('7', 15), 7);
    assert.equal(clampLimit('40', 15), 15);
    assert.equal(clampLimit('0', 15), 1);
    assert.equal(clampLimit('2.9', undefined), 2);
    assert.equal(clampLimit('', 15), null);
    assert.equal(clampLimit('abc', 15), null);
});

test('two versions differ by the settings that changed, the prompt first, whichever spelling the card uses', () => {
    const changes = cardDiff({ name: 'A', start_mode: 'draft', prompt: 'one', allowed_writes: [] }, { name: 'A', start_mode: 'by_itself', prompt: 'two', allowed_writes: ['github.add_label'] });
    assert.deepEqual(changes.map((change) => change.key), ['prompt', 'startMode', 'allowedWrites']);
    assert.equal(changes[0].isText, true);
    assert.deepEqual([changes[1].label, changes[1].before, changes[1].after], ['Starting threads', 'draft', 'by_itself']);
    assert.equal(changes[2].after, 'github.add_label');
});

test('the first version differs from nothing', () => {
    assert.ok(cardDiff(null, { name: 'A', prompt: 'x' }).length === 2);
});

import { suggestionLine } from './cardEdit.ts';

test('a suggestion reads as one line, with a single value unwrapped', () => {
    assert.equal(suggestionLine('runs_per_day', [4], [6]), 'Runs per day: 4 to 6');
    assert.equal(suggestionLine('start_mode', 'draft', 'by_itself'), 'Starting threads: draft to by_itself');
    assert.equal(suggestionLine('open_at_once', null, 8), 'Open at once: none to 8');
    assert.equal(suggestionLine('allowed_writes', [], ['github.add_label']), 'May change: none to github.add_label');
});

test('a change to one repository limit sends all guardrails, so none is lost', () => {
    const changes = changesOf(card, guardrails, { repositoryLimits: { 'acme/app': { runs_per_day: 2, open_at_once: 1 } } });
    assert.deepEqual(payloadOf(changes), { guardrails: { open_at_once: 6, repositories: { 'acme/app': { runs_per_day: 2, open_at_once: 1 } } } });
});

test('a change to a team limit keeps the limits of each repository', () => {
    const changes = changesOf(card, guardrails, { guardrails: { open_at_once: 7 } });
    assert.deepEqual(payloadOf(changes), { guardrails: { open_at_once: 7, repositories: { 'acme/app': { runs_per_day: 2 } } } });
});

test('an emptied repository limit follows the automation again', () => {
    assert.deepEqual(withRepositoryLimit({ 'acme/app': { runs_per_day: 2 } }, 'acme/app', 'runs_per_day', null), {});
    assert.deepEqual(withRepositoryLimit({}, 'acme/api', 'open_at_once', 3), { 'acme/api': { open_at_once: 3 } });
});

test('limits per repository sent as an empty list read as none, and clearing them is no change', () => {
    assert.deepEqual(changesOf(card, { ...guardrails, repositoryLimits: [] }, { repositoryLimits: {} }), {});
});

test('asks before another box or a close only when something changed', () => {
    assert.equal(boxRequest(true, 'prompt', 'where'), 'ask');
    assert.equal(boxRequest(true, 'prompt', null), 'ask');
    assert.equal(boxRequest(false, 'prompt', 'where'), 'show');
    assert.equal(boxRequest(true, 'prompt', 'prompt'), 'show');
});
