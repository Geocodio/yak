import assert from 'node:assert/strict';
import { test } from 'node:test';
import { chipText, failedChecks, fixesOf, reviewStatusText } from './reviewStatus.ts';

const counts = { done: 0, total: 0, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 0, retries: 0, asked: 0 };
const people = { approvedBy: [], isAsked: false, askedAt: null, approvalsNeeded: null, canAssign: false, replyTo: [], isDecline: false };
const full = (status) => ({ tone: 'idle', at: null, reason: null, blockers: [], hasOpenQuestion: false, stop: null, ...status, counts: { ...counts, ...status.counts }, people: { ...people, ...status.people } });
const words = (status) => Object.values(reviewStatusText(full(status), () => '14:00'));

test('names the item Yak is on, never one past the last', () => {
    assert.deepEqual(words({ key: 'fixing', counts: { done: 2, total: 5, round: 1 } }), ['Fixing 3 of 5', 'Round 1']);
    assert.equal(words({ key: 'fixing', counts: { done: 5, total: 5 } })[0], 'Fixing 5 of 5');
});

test('a later round says what is new and what gets another try', () => {
    const why = (counts) => words({ key: 'fixing', counts })[1];

    assert.equal(why({ total: 5, round: 3 }), 'Round 3 · 5 new problems');
    assert.equal(why({ total: 1, round: 4, retries: 1 }), 'Round 4 · trying another way, because the last fix did not work');
    assert.equal(why({ total: 4, round: 3, retries: 1 }), 'Round 3 · 3 new problems, and another way for 1');
    assert.equal(why({ total: 1, round: 3, asked: 1 }), 'Round 3');
    assert.equal(why({ total: 3, round: 3, asked: 1 }), 'Round 3 · 2 new problems');
    assert.equal(why({ total: 2, round: 3, retries: 1, asked: 1 }), 'Round 3 · trying another way, because the last fix did not work');
});

test('an open question shows while Yak works', () => {
    assert.deepEqual(words({ key: 'checking', hasOpenQuestion: true, counts: { questions: 1, round: 2 } }), ['Checking the fixes', 'Round 2 · 1 question for you']);
});

test('questions come first, with what is not fixed behind them', () => {
    assert.equal(words({ key: 'needs_you', counts: { questions: 3 } })[0], '3 questions for you');
    assert.equal(words({ key: 'needs_you', counts: { stuck: 1 } })[0], '1 fix did not work');
    const beside = (reason) => words({ key: 'needs_you', stop: reason && { reason, count: 2, rounds: 3 }, counts: { questions: 1, stuck: 2, round: 12 } });

    assert.deepEqual(beside(null), ['1 question for you', '2 fixes did not work']);
    assert.deepEqual(beside('rounds'), ['1 question for you', '2 not fixed after 3 rounds']);
    assert.deepEqual(beside('no_push'), ['1 question for you', '2 fixes are not on GitHub']);
    assert.deepEqual(beside('failed'), ['1 question for you', '2 not fixed']);
});

test('says what is behind a question, a stuck fix, a pause and a clean review', () => {
    assert.equal(words({ key: 'needs_you', counts: { questions: 1, done: 5, total: 5 } })[1], 'Everything else is fixed and checked');
    assert.equal(words({ key: 'needs_you', counts: { questions: 1, done: 4, total: 5 } })[1], null);
    assert.equal(words({ key: 'needs_you', counts: { stuck: 1, round: 3, done: 5, total: 5 } })[1], 'Yak tried twice');
    assert.equal(words({ key: 'paused', at: '2026-12-19T14:00:00Z', counts: { done: 2, total: 5 } })[1], '2 of 5 fixed · resets at 14:00');
    assert.equal(words({ key: 'ready', counts: { total: 5, round: 1 } })[1], '5 items settled in 1 round');
});

test('a stop with open items says what happened to them', () => {
    const stopped = (reason, count, rounds = 1) => words({ key: 'needs_you', stop: { reason, count, rounds }, counts: { stuck: count, toFix: count, round: 12 } });

    assert.deepEqual(stopped('returned', 2), ['2 fixes need your call', 'Everything else is fixed and checked']);
    assert.deepEqual(words({ key: 'needs_you', stop: { reason: 'returned', count: 1, rounds: 2 }, counts: { stuck: 1, newCommits: 1 } }), ['1 fix needs your call', null]);
    assert.deepEqual(words({ key: 'needs_you', stop: { reason: 'returned', count: 1, rounds: 2 }, counts: { stuck: 2 } }), ['1 fix needs your call', null]);
    assert.deepEqual(stopped('rounds', 2, 3), ['2 not fixed', 'Stopped after 3 rounds']);
    assert.deepEqual(stopped('no_push', 2), ['2 fixes are not on GitHub', 'Yak could not push them']);
    assert.deepEqual(stopped('no_push', 1), ['1 fix is not on GitHub', 'Yak could not push it']);
    assert.deepEqual(stopped('failed', 3), ['Yak stopped while fixing', '3 not fixed']);
});

test('times come in the words of the reader', () => {
    assert.deepEqual(words({ key: 'paused', at: '2026-12-19T14:00:00Z' }), ['Paused at the usage limit', 'Resets at 14:00']);
    assert.deepEqual(words({ key: 'paused', at: '2026-12-19T14:00:00Z', reason: 'In another thread' }), ['Paused at the usage limit', 'In another thread']);
    assert.equal(words({ key: 'fixing', hasOpenQuestion: true, reason: 'In another thread', counts: { total: 2, questions: 1 } })[1], 'In another thread');
    assert.equal(words({ key: 'needs_you', reason: 'In another thread', counts: { stuck: 1, round: 3 } })[1], 'In another thread');
    assert.equal(words({ key: 'needs_you', reason: 'In another thread', counts: { questions: 1, done: 2, total: 2 } })[1], 'In another thread');
    assert.deepEqual(words({ key: 'unreviewed_commits', at: '2026-12-19T14:00:00Z', counts: { newCommits: 1 } }), ['New commits to review', 'Waiting for the thread to settle · Review at 14:00']);
});

test('a finished review names what stands before the merge', () => {
    const blocked = (kinds, extra = {}) => words({ key: 'reviewed', blockers: kinds.map((kind) => (typeof kind === 'string' ? { kind, name: null } : kind)), people: extra });

    assert.deepEqual(blocked(['approval'], { canAssign: true, approvalsNeeded: 1 }), ['Assign a reviewer', 'GitHub needs 1 approval']);
    assert.deepEqual(blocked(['approval'], { canAssign: true, approvalsNeeded: 2 }), ['Assign a reviewer', 'GitHub needs 2 approvals']);
    assert.deepEqual(blocked(['approval']), ['Approval needed', 'GitHub needs an approval']);
    assert.deepEqual(blocked(['checks', 'approval']), ['Checks failed', null]);
    assert.deepEqual(blocked(['conflict']), ['Merge conflict', null]);
    assert.deepEqual(blocked(['github']), ['GitHub blocks the merge', null]);
    assert.deepEqual(blocked(['checks_running']), ['Waiting for checks', null]);
    assert.deepEqual(blocked(['findings']), ['Reviewed', 'Findings are still open']);
});

test('waiting for people names them, and says since when', () => {
    const asked = (askedAt, ...names) => full({ key: 'reviewed', blockers: names.map((name) => ({ kind: 'teammate', name })), people: { isAsked: true, askedAt } });
    const text = (status) => Object.values(reviewStatusText(status, () => '14:00'));
    const ago = (minutes) => new Date(Date.now() - minutes * 60_000).toISOString();

    assert.deepEqual(text(asked(ago(0), 'Priya')), ['Waiting for Priya to review', 'Assigned just now']);
    assert.deepEqual(text(asked(ago(30), 'Priya', 'Sam')), ['Waiting for Priya and Sam to review', 'Assigned 14:00']);
    assert.match(text(asked(ago(3 * 1440), 'Priya'))[1], /^Assigned (?!14:00)\S+/);
    assert.deepEqual(text(asked(null, 'Priya', 'Sam', 'Ana')), ['Waiting for Priya, Sam and Ana to review', null]);
    assert.equal(chipText(asked(null, 'Priya')), 'Waiting for Priya');
});

test('ready says who approved, or that nobody was asked', () => {
    assert.deepEqual(words({ key: 'ready', people: { approvedBy: ['Priya'] }, counts: { total: 5, round: 1 } }), ['Ready to merge', 'Approved by Priya']);
    assert.deepEqual(words({ key: 'ready', people: { canAssign: true } }), ['Ready to merge', 'No reviewer assigned']);
});

test('a reply that waits says whose comment it answers', () => {
    const one = { key: 'reply', counts: { replies: 1 }, people: { replyTo: ['Priya'], isDecline: true } };

    assert.deepEqual(words(one), ["Check Yak's reply to Priya", 'Yak does not want to make a change Priya asked for']);
    assert.equal(chipText(full(one)), 'Check a reply to Priya');
    assert.deepEqual(words({ key: 'reply', counts: { replies: 2 }, people: { replyTo: ['Priya', 'Sam'], isDecline: true } }), ['Check 2 replies', null]);
});

test('a merge conflict that Yak resolves has a title and no detail', () => {
    assert.deepEqual(words({ key: 'resolving', tone: 'work' }), ['Fixing a merge conflict', null]);
});

test('names at most three failed checks and counts the rest', () => {
    const failing = (...names) => failedChecks({ blockers: [...names.map((name) => ({ kind: 'checks', name, url: `https://github.test/${name}` })), { kind: 'approval', name: null }] });

    assert.deepEqual(failing('tests'), { shown: [{ name: 'tests', url: 'https://github.test/tests' }], more: 0 });
    assert.equal(failing('a', 'b', 'c').more, 0);
    assert.deepEqual([failing('a', 'b', 'c', 'd', 'e').shown.map(({ name }) => name), failing('a', 'b', 'c', 'd', 'e').more], [['a', 'b', 'c'], 2]);
    assert.deepEqual(failedChecks({ blockers: [{ kind: 'checks', name: null }] }), { shown: [], more: 0 });
});

test('failed checks that Yak fixes in another thread say where, and only when all of them are', () => {
    const fix = (state, number) => ({ state, number, url: `https://github.test/${number}`, isAwaited: true });
    const checks = (...fixes) => full({ key: 'reviewed', tone: 'you', blockers: fixes.map((entry, index) => ({ kind: 'checks', name: `check ${index}`, url: '', ...(entry === null ? {} : { fix: entry }) })) });
    const titleOf = (...fixes) => reviewStatusText(checks(...fixes), String).title;

    assert.equal(titleOf(fix('open', 9)), 'Already fixed in #9');
    assert.equal(titleOf(fix('open', 9), fix('open', 9)), 'Already fixed in #9');
    assert.equal(titleOf(fix('open', 9), fix('open', 10)), 'Already fixed in #9 and #10');
    assert.equal(titleOf(fix('working', null)), 'Yak is fixing this in another thread');
    assert.equal(titleOf(fix('merged', 9)), 'Updating this branch');
    assert.equal(titleOf(fix('open', 9), null), 'Checks failed');
    assert.equal(fixesOf(checks(fix('open', 9), null)), null);
    assert.equal(chipText(checks(fix('open', 9))), 'Checks failed');
});
