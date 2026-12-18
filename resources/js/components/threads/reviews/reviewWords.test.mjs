import assert from 'node:assert/strict';
import { test } from 'node:test';
import { bySeverity, codeParts, combineGlyphs, deepSummary, elapsedText, glyphLabel, hasLimitLifted, initialsOfLogin, placeByTime, shownFindings, skipText, stoppedSentence } from './reviewWords.ts';

const finding = (id, severity, isQuestion = false) => ({ id, severity, isQuestion, file: 'a.php', line: id, body: 'x', proof: null });

test('says how long a review has run', () => {
    const start = '2026-12-17T10:00:00Z';

    assert.equal(elapsedText(start, Date.parse(start) + 45_000), '45s');
    assert.equal(elapsedText(start, Date.parse(start) + 2 * 60_000), '2m');
    assert.equal(elapsedText(start, Date.parse(start) + 65 * 60_000), '1h 5m');
    assert.equal(elapsedText(start, Date.parse(start) - 5_000), '0s');
});

test('a usage limit has lifted once its time has come, or when it has no time', () => {
    assert.equal(hasLimitLifted(null, 0), true);
    assert.equal(hasLimitLifted('2026-12-17T14:00:00Z', Date.parse('2026-12-17T13:59:59Z')), false);
    assert.equal(hasLimitLifted('2026-12-17T14:00:00Z', Date.parse('2026-12-17T14:00:00Z')), true);
});

test('says why a review stopped, and that Yak will not retry on the usage limit', () => {
    assert.equal(stoppedSentence({ kind: 'usage_limit', resetsAt: null, message: null }, 214, false), "Yak's review of #214 stopped: the shared Claude account hit its 5-hour limit. Yak won't retry on its own.");
    assert.equal(stoppedSentence({ kind: 'timeout', resetsAt: null, message: null }, 214, false), "Yak's review of #214 failed: the run timed out.");
    assert.equal(stoppedSentence({ kind: 'other', resetsAt: null, message: 'boom' }, 214, false), "Yak's review of #214 failed: boom");
    assert.equal(stoppedSentence({ kind: 'other', resetsAt: null, message: null }, 214, false), "Yak's review of #214 failed.");
    assert.equal(stoppedSentence(null, 214, true), "The deep review of #214 didn't finish. The fast review stands.");
});

test('words a skip by its code and falls back to the stored reason', () => {
    assert.equal(skipText('draft', 'draft PR'), 'Skipped: draft');
    assert.equal(skipText('fork', 'x'), 'Skipped: from a fork');
    assert.equal(skipText('author_not_allowed', 'x'), 'Skipped: the author is not allowed to start Yak');
    assert.equal(skipText('yak_authored_self_review_off', 'x'), 'Skipped: Yak-authored, self-review off');
    assert.equal(skipText('bot_in_public_repository', 'a bot pull request'), 'Skipped: a bot pull request');
});

test('names the chip for a screen reader', () => {
    assert.equal(glyphLabel({ tone: 'fail', mustFix: 2, activity: null }), 'Yak review: 2 to fix');
    assert.equal(glyphLabel({ tone: 'ok', mustFix: 0, activity: null }), 'Yak review: nothing to fix');
    assert.equal(glyphLabel({ tone: 'fail', mustFix: 2, activity: 'running' }), 'Yak review: 2 to fix, Yak is reviewing');
    assert.equal(glyphLabel({ tone: null, mustFix: 0, activity: 'limit' }), 'the review stopped on the usage limit');
});

test('cuts inline code out of a sentence', () => {
    assert.deepEqual(codeParts('Loads every `usage_days` row.'), [
        { text: 'Loads every ', isCode: false },
        { text: 'usage_days', isCode: true },
        { text: ' row.', isCode: false },
    ]);
    assert.deepEqual(codeParts('No code'), [{ text: 'No code', isCode: false }]);
    assert.deepEqual(codeParts('Lone ` tick'), [{ text: 'Lone ` tick', isCode: false }]);
});

test('orders findings by severity with questions last, and shows three', () => {
    const findings = [finding(1, 'consider'), finding(2, 'consider', true), finding(3, 'must_fix'), finding(4, 'should_fix'), finding(5, 'must_fix')];

    assert.deepEqual(bySeverity(findings).map((item) => item.id), [3, 5, 4, 1, 2]);

    const { shown, more } = shownFindings(findings);

    assert.deepEqual(shown.map((item) => item.id), [3, 5, 4]);
    assert.deepEqual(more.map((item) => item.id), [1, 2]);
});

test('takes initials from a login', () => {
    assert.equal(initialsOfLogin('priya-shah'), 'PR');
    assert.equal(initialsOfLogin('x'), 'X');
});

test('places an event after the last entry at or before its time', () => {
    const entries = [{ at: '2026-12-17T10:00:00Z' }, { at: '2026-12-17T10:30:00Z' }, { at: null }, { at: '2026-12-17T11:00:00Z' }];
    const timeOf = (entry) => (entry.at === null ? null : Date.parse(entry.at));

    assert.equal(placeByTime(entries, timeOf, '2026-12-17T10:36:00Z'), 1);
    assert.equal(placeByTime(entries, timeOf, '2026-12-17T09:00:00Z'), -1);
    assert.equal(placeByTime(entries, timeOf, '2026-12-17T12:00:00Z'), 3);
});

test('combines the chips of several pull requests into one', () => {
    assert.equal(combineGlyphs([null, undefined]), null);
    assert.deepEqual(combineGlyphs([{ tone: 'ok', mustFix: 0, activity: null }, { tone: 'fail', mustFix: 2, activity: 'held' }, { tone: 'warn', mustFix: 1, activity: 'running' }]), { tone: 'fail', mustFix: 3, activity: 'running' });
    assert.deepEqual(combineGlyphs([{ tone: null, mustFix: 0, activity: 'limit' }]), { tone: null, mustFix: 0, activity: 'limit' });
});

test('says what a finished deep review added and withdrew', () => {
    assert.equal(deepSummary(1, 1), 'added 1 finding, withdrew 1 finding');
    assert.equal(deepSummary(2, 0), 'added 2 findings');
    assert.equal(deepSummary(0, 3), 'added nothing, withdrew 3 findings');
});
