import assert from 'node:assert/strict';
import test from 'node:test';
import { buttonsOf, headlineWords, lineOf, tabMarkOf, waitingHeadline, waitsForPerson, yakDoneLine } from './feedbackWords.ts';

const priya = { login: 'priya', name: 'Priya', avatarUrl: null, isViewer: false };
const sam = { login: 'sam', name: 'Sam', avatarUrl: null, isViewer: false };
const headline = (kind, extra = {}) => ({ kind, people: [priya], itemKey: null, count: 0, fixed: 0, answered: 0, at: null, ...extra });
const status = (key, tone, extra = {}) => ({ key, tone, at: null, reason: null, blockers: [], hasOpenQuestion: false, stop: null, counts: {}, ...extra });
const item = (state, author = priya) => ({ key: state, state, isOpen: !['fixed', 'answered', 'left', 'note', 'resolved'].includes(state), author });
const view = (shown, items = [], found = []) => ({ status: shown, review: {}, tab: { items: found, feedback: { items } } });

test('the sentence on top names who it is about', () => {
    const titles = [
        [headline('reply'), 'A reply to Priya is ready', 'Read it before it goes to GitHub', 'Read it'],
        [headline('answer', { count: 2 }), 'Priya asks you something', 'Yak works on 2 more', 'Answer'],
        [headline('answer', { people: [{ ...priya, isViewer: true }] }), 'Yak answered your question', 'Read it before it goes to GitHub', 'Answer'],
        [headline('choose', { people: [priya, sam] }), 'Priya and Sam want different things', 'Yak waits for your choice', 'Choose'],
        [headline('working', { count: 3 }), 'Yak works on what Priya asked', '3 left', null],
        [headline('ask_again', { fixed: 3, answered: 1 }), 'Priya got an answer on everything', '3 fixed, 1 answered', 'Ask Priya to look again'],
        [headline('not_posted'), 'Your reply did not post', 'Priya did not see it yet', 'Show it'],
    ];

    for (const [given, title, sub, button] of titles) {
        assert.deepEqual([headlineWords(given, null).title, headlineWords(given, null).sub, headlineWords(given, null).button], [title, sub, button]);
    }
    assert.equal(headlineWords(headline('asked'), '2 hours ago').sub, 'Asked 2 hours ago');
    assert.equal(headlineWords(headline('status'), null), null);
});

test('every state that waits for a person leaves them something to press or to choose', () => {
    for (const state of ['not_posted', 'answer', 'unclear', 'outside']) {
        assert.equal(waitsForPerson({ state }), true);
        assert.ok(buttonsOf({ state, canUndo: false, isFixed: false, sha: null }).some(({ action }) => action === 'fix'), state);
        assert.ok(buttonsOf({ state, canUndo: false, isFixed: false, sha: null }).some(({ action }) => action === 'dismiss'), state);
    }
    assert.equal(waitsForPerson({ state: 'fixing' }), false);
});

test('a press that Yak did not take up yet can only be undone', () => {
    assert.deepEqual(buttonsOf({ state: 'next', canUndo: true, isFixed: false, sha: null }).map(({ action }) => action), ['undo']);
    assert.deepEqual(buttonsOf({ state: 'fixed', canUndo: false, isFixed: true, sha: 'b72d4f1' }).map(({ action }) => action), ['reply', 'revert']);
});

test('a reply that waits under a fix offers what the server takes: revert it, and never another change', () => {
    for (const state of ['answer', 'not_posted']) {
        assert.deepEqual(buttonsOf({ state, canUndo: false, isFixed: true, sha: 'b72d4f1' }).map(({ action }) => action), ['revert', 'dismiss']);
        assert.deepEqual(buttonsOf({ state, canUndo: false, isFixed: true, sha: null }).map(({ action }) => action), ['dismiss']);
    }
});

test('the tab shows who waits for the person and how much is open', () => {
    const mark = tabMarkOf([view(status('fixing', 'work'), [item('next'), item('fixed'), item('answer', sam)], [{ state: 'open', source: 'yak', request: null, choice: null, reply: null }])]);

    assert.deepEqual(mark, { person: sam, open: 3, kind: 'open' });
    assert.equal(tabMarkOf([view(status('ready', 'good'), [item('note')])]).kind, 'ready');
    const merged = view(status('merged', 'good'), [item('open')], [{ state: 'open', source: 'yak', request: null, choice: null, reply: null }]);
    merged.tab.feedback.isClosed = true;
    assert.equal(tabMarkOf([merged]), null);
    assert.equal(tabMarkOf([view(status('failed', 'you'))]).kind, 'alert');
    assert.equal(tabMarkOf([view(status('needs_you', 'you', { reason: 'In another thread' }))]), null);
    assert.equal(tabMarkOf([view(status('reviewing', 'work'))]), null);
});

test('the lines of the conversation say how much of it was fixed', () => {
    assert.equal(lineOf({ kind: 'fixed', count: 1, total: 4, author: priya }), "Yak fixed 1 of Priya's comments");
    assert.equal(lineOf({ kind: 'fixed', count: 4, total: 4, author: priya }), "Yak fixed all 4 of Priya's comments");
    assert.equal(lineOf({ kind: 'fixed', count: 1, total: 1, author: { ...priya, isViewer: true } }), 'Yak fixed your comment');
    assert.equal(lineOf({ kind: 'asked_again', count: 0, total: 0, author: priya }), 'Priya was asked to look again');
});

test('what Yak did fits on one line', () => {
    assert.equal(yakDoneLine([{ state: 'fixed' }, { state: 'confirmed' }, { state: 'left' }]), '2 fixed, 1 settled');
});

test('the bar above the message box announces what waits, unless the pull request itself needs the person', () => {
    const waiting = (kind, shown, itemKey = 'thread:1') => waitingHeadline({ status: shown, tab: { feedback: { headline: headline(kind, { itemKey }) } } });

    for (const kind of ['reply', 'answer', 'unclear']) {
        assert.equal(waiting(kind, status('ready', 'good'))?.itemKey, 'thread:1', kind);
        assert.equal(waiting(kind, status('failed', 'you')), null, kind);
    }
    assert.equal(waiting('reply', status('ready', 'good')).title, 'A reply to Priya is ready');
    assert.equal(waiting('not_posted', status('failed', 'you')).title, 'Your reply did not post');
    assert.equal(waiting('working', status('fixing', 'work')), null);
    assert.equal(waiting('reply', status('ready', 'good'), null), null);
});
