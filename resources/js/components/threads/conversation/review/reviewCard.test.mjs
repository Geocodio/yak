import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardEventOf, cardWords, clipFor, needsMp4, nextMoment } from './reviewCard.ts';

const url = 'https://github.com/acme/app/pull/214';
const event = (key, at, extra = {}) => ({ key, kind: 'review_posted', at, pullRequest: { number: 214, url, repo: 'acme/app' }, findings: [], totalFindings: 0, ...extra });
const review = (key) => ({ pullRequest: { number: 214, url, repo: 'acme/app' }, status: { key } });
const status = (key, blockers = []) => ({ key, tone: 'good', counts: { done: 0, total: 0, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 0 }, at: null, reason: null, blockers, hasOpenQuestion: false });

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

test('says what is missing, and when it can merge', () => {
    assert.deepEqual(cardWords(status('reviewed', [{ kind: 'checks_running', name: null }]), 702), { title: 'Yak reviewed #702', detail: 'Waiting for CI' });
    assert.deepEqual(cardWords(status('reviewed', [{ kind: 'teammate', name: 'Priya Shah' }]), 702), { title: 'Yak reviewed #702', detail: 'Waiting for Priya Shah' });
    assert.deepEqual(cardWords(status('reviewed'), 702), { title: 'Yak reviewed #702', detail: 'Nothing to fix' });
    assert.deepEqual(cardWords(status('ready'), 702), { title: '#702 is ready to merge', detail: 'Nothing to fix' });
    assert.deepEqual(cardWords(status('merged'), 702), { title: '#702 merged', detail: null });
});
