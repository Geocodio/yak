import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardChecks, cardEventOf, cardOf, cardTitle, threadParts } from './reviewCard.ts';

const url = 'https://github.com/acme/app/pull/214';
const event = (key, at, extra = {}) => ({ key, kind: 'review_posted', at, pullRequest: { number: 214, url, repo: 'acme/app' }, findings: [], totalFindings: 0, ...extra });
const review = (key) => ({ pullRequest: { number: 214, url, repo: 'acme/app' }, status: { key, blockers: [] } });
const status = (key, blockers = []) => ({ key, tone: 'good', counts: { done: 0, total: 0, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 0, retries: 0, asked: 0 }, at: null, reason: null, blockers, hasOpenQuestion: false });

const first = event('r1', '2026-12-19T10:00:00Z');
const second = event('r2', '2026-12-19T11:00:00Z');

test('only the newest review of a settled pull request is a card', () => {
    for (const key of ['reviewed', 'ready', 'merged']) {
        assert.equal(cardEventOf([second, first], review(key))?.key, 'r2');
    }

    for (const key of ['reviewing', 'unreviewed_commits', 'needs_you', 'closed', 'fixing']) {
        assert.equal(cardEventOf([first, second], review(key)), null);
    }
});

test('a newest review with findings is no card, nor is another kind of event or another repository', () => {
    const elsewhere = { number: 214, url: 'https://github.com/acme/api/pull/214', repo: 'acme/api' };

    assert.equal(cardEventOf([first, { ...second, totalFindings: 2 }], review('ready')), null);
    assert.equal(cardEventOf([first, { ...second, findings: [{}] }], review('ready')), null);
    assert.equal(cardEventOf([first, { ...second, kind: 'deep_finished' }], review('ready'))?.key, 'r1');
    assert.equal(cardEventOf([{ ...first, pullRequest: elsewhere }], review('ready')), null);
    assert.equal(cardEventOf([{ ...first, round: 1 }, { ...second, kind: 'deep_finished', round: 1, totalFindings: 8 }], review('ready')), null);
    assert.equal(cardEventOf([first], { ...review('reviewed'), status: { key: 'reviewed', blockers: [{ kind: 'findings', name: null }] } }), null);
});

test('a review is new only when it comes in while the page is open', () => {
    const shown = [];
    let known;

    for (const [key, events] of [['reviewing', [first]], ['reviewed', [first]], ['needs_you', [first]], ['reviewed', [first]], ['reviewing', [first, second]], ['ready', [first, second]], ['reviewed', [first, second]], ['ready', [first, second]]]) {
        // While a review runs again, its event is not there yet.
        const card = cardOf(known, key === 'reviewing' ? [first] : events, review(key));
        known = card.newest;
        shown.push([card.eventKey, card.isNew]);
    }

    assert.deepEqual(shown, [[null, false], ['r1', false], [null, false], ['r1', false], [null, false], ['r2', true], ['r2', false], ['r2', false]]);
    assert.deepEqual(cardOf(undefined, [first], review('ready')), { eventKey: 'r1', isNew: false, newest: 'r1' });
    assert.deepEqual(cardOf(undefined, [{ ...first, totalFindings: 1 }], review('blocked')), { eventKey: null, isNew: false, newest: null });
    assert.deepEqual(cardOf(null, [first], review('reviewed')), { eventKey: 'r1', isNew: true, newest: 'r1' });
});

test('the thread has one part per check, and no gaps once all are done', () => {
    const parts = (...states) => threadParts(states.map((state) => ({ word: state, state }))).map(({ from, length }) => [from, length]);

    assert.deepEqual(parts('done'), [[0, 100]]);
    assert.deepEqual(parts('done', 'done'), [[0, 50], [50, 50]]);
    assert.deepEqual(parts('done', 'running'), [[0, 49.5], [50.5, 49.5]]);
    assert.deepEqual(threadParts([]), []);
});

test('names the pull request and where it stands', () => {
    assert.equal(cardTitle('reviewed', 702), 'Yak reviewed #702');
    assert.equal(cardTitle('ready', 702), '#702 is ready to merge');
    assert.equal(cardTitle('merged', 702), '#702 merged');
});

test('lists what a merge needs, and how far each is', () => {
    const view = (key, blockers = [], ci = 'passed', approvedBy = []) => ({ status: { ...status(key, blockers), people: { approvedBy } }, tab: { checks: { state: ci, passed: 0, total: 0 } } });
    const marks = (...parts) => cardChecks(view(...parts)).map(({ word, state }) => `${word}:${state}`);
    const approved = ['Priya'];

    assert.deepEqual(marks('ready', [], 'passed', approved), ['Yak:done', 'CI:done', 'Priya:done']);
    assert.deepEqual(marks('reviewed', [{ kind: 'checks_running', name: null }], 'running'), ['Yak:done', 'CI:running']);
    assert.deepEqual(marks('reviewed', [{ kind: 'checks', name: null }, { kind: 'conflict', name: null }], 'failed'), ['Yak:done', 'CI:failed', 'Conflict:failed']);
    assert.deepEqual(marks('reviewed', [{ kind: 'approval', name: null }]), ['Yak:done', 'CI:done', 'Approval:waiting']);
    assert.deepEqual(marks('reviewed', [{ kind: 'teammate', name: 'Sam' }], 'passed', approved), ['Yak:done', 'CI:done', 'Priya:done', 'Sam:waiting']);
    assert.deepEqual(marks('reviewed', ['Sam', 'Ana', 'Ben'].map((name) => ({ kind: 'teammate', name }))), ['Yak:done', 'CI:done', '3 people:waiting']);
    // Nothing to show for a repository without CI, or a pull request nobody has to approve.
    assert.deepEqual(marks('ready', [], 'none'), ['Yak:done']);
    assert.deepEqual(marks('merged', [], 'passed', approved), []);
});
