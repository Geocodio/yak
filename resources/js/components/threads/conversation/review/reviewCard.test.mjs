import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardChecks, cardEventOf, cardTitle, clipFor, firstMoment, needsMp4, nextMoment } from './reviewCard.ts';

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

test('plays a clip only for a change, and stamps each review once', () => {
    const at = (eventKey, key) => ({ eventKey, status: key });

    assert.equal(clipFor(null, at('r1', 'reviewed'), true), null);
    assert.equal(clipFor(null, at('r1', 'ready'), true), null);
    assert.equal(clipFor(at(null, 'reviewing'), at('r1', 'reviewed'), true), 'stamp');
    assert.equal(clipFor(at('r1', 'checking'), at('r2', 'reviewed'), true), 'stamp');
    assert.equal(clipFor(at('r1', 'needs_you'), at('r1', 'reviewed'), true), null);
    assert.equal(clipFor(at('r1', 'reviewed'), at('r1', 'ready'), true), 'gate');
    assert.equal(clipFor(at('r1', 'ready'), at('r1', 'ready'), true), null);
    assert.equal(clipFor(at('r1', 'reviewing'), at('r2', 'ready'), true), 'only');
    assert.equal(clipFor(at('r1', 'ready'), at('r1', 'merged'), true), null);
    assert.equal(clipFor(at('r1', 'reviewed'), at('r1', 'unreviewed_commits'), false), null);
});

test('remembers the review that was stamped while there is no card, and opens the gate again', () => {
    const clips = [];
    let moment = null;

    for (const key of ['reviewing', 'reviewed', 'needs_you', 'fixing', 'reviewed', 'ready', 'reviewed', 'ready', 'ready']) {
        const card = ['reviewed', 'ready'].includes(key) ? first : null;
        const now = nextMoment(moment, card, key);
        clips.push(clipFor(moment, now, card !== null));
        moment = now;
    }

    assert.deepEqual(clips, [null, 'stamp', null, null, null, 'gate', null, 'gate', null]);
});

test('every WebKit browser gets the MP4, also a web view that does not say Safari', () => {
    const webkit = [
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/137.0.0.0 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
    ];
    const others = [
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Mobile Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36 Edg/137.0.0.0',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:139.0) Gecko/20100101 Firefox/139.0',
    ];

    webkit.forEach((agent) => assert.equal(needsMp4(agent), true, agent));
    others.forEach((agent) => assert.equal(needsMp4(agent), false, agent));
});

test('a review that was there when the page opened is not stamped again', () => {
    const opened = firstMoment([first], review('needs_you'));

    assert.deepEqual(opened, { eventKey: 'r1', status: 'needs_you' });
    assert.equal(clipFor(opened, nextMoment(opened, first, 'reviewed'), true), null);
    assert.equal(clipFor(opened, nextMoment(opened, first, 'ready'), true), 'gate');
    assert.equal(clipFor(opened, nextMoment(opened, second, 'reviewed'), true), 'stamp');
    assert.deepEqual(firstMoment([], review('reviewing')), { eventKey: null, status: 'reviewing' });
    assert.deepEqual(firstMoment([{ ...first, totalFindings: 1 }], review('blocked')), { eventKey: null, status: 'blocked' });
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
