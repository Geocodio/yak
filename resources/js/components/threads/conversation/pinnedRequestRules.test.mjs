import assert from 'node:assert/strict';
import { test } from 'node:test';
import { endsPinnedRequest, isPinnableRequest, pinnedRequest } from './pinnedRequestRules.ts';

test('nothing is pinned while every request is below the top edge', () => {
    assert.equal(pinnedRequest([{ top: 90, bottom: 120 }, { top: 600, bottom: 700 }]), null);
});

test('a request that scrolled out above is pinned', () => {
    assert.equal(pinnedRequest([{ top: -300, bottom: -200 }, { top: 600, bottom: 700 }]), 0);
});

test('a request that is still partly visible is not pinned', () => {
    assert.equal(pinnedRequest([{ top: -50, bottom: 30 }]), null);
});

test('the request before is pinned once the reader scrolls above the later one', () => {
    const positions = [{ top: -900, bottom: -800 }, { top: 200, bottom: 280 }, { top: 1200, bottom: 1300 }];

    assert.equal(pinnedRequest(positions), 0);
});

test('a request that starts at the top hides the one before', () => {
    assert.equal(pinnedRequest([{ top: -300, bottom: -20 }, { top: 0, bottom: 250 }]), null);
    assert.equal(pinnedRequest([{ top: -300, bottom: -20 }, { top: 60, bottom: 250 }]), null);
});

test('a request lower on the screen leaves the one before pinned', () => {
    assert.equal(pinnedRequest([{ top: -300, bottom: -20 }, { top: 120, bottom: 250 }]), 0);
});

test('the latest request above the edge wins over earlier ones', () => {
    assert.equal(pinnedRequest([{ top: -2000, bottom: -1900 }, { top: -700, bottom: -600 }, { top: 400, bottom: 500 }]), 1);
});

test('a short conversation, such as one above a phone keyboard, pins nothing', () => {
    assert.equal(pinnedRequest([{ top: -300, bottom: -200 }, { top: 600, bottom: 700 }], 200), null);
    assert.equal(pinnedRequest([{ top: -300, bottom: -200 }, { top: 600, bottom: 700 }], 500), 0);
});

test('no request at all pins nothing', () => {
    assert.equal(pinnedRequest([]), null);
});

const plain = { isRetry: false, bodyHtml: '<p>Fix the header</p>', decision: null };

test('a typed message takes part', () => {
    assert.equal(isPinnableRequest(plain), true);
});

test('retries, cards and empty bodies stay out', () => {
    assert.equal(isPinnableRequest({ ...plain, isRetry: true }), false);
    assert.equal(isPinnableRequest({ ...plain, answeredQuestions: { questions: [] } }), false);
    assert.equal(isPinnableRequest({ ...plain, review: { state: 'commented' } }), false);
    assert.equal(isPinnableRequest({ ...plain, decision: { role: 'pick' } }), false);
    assert.equal(isPinnableRequest({ ...plain, decision: { role: 'mix' } }), false);
    assert.equal(isPinnableRequest({ ...plain, noteSet: { notes: [] } }), false);
    assert.equal(isPinnableRequest({ ...plain, email: { noteHtml: '', forwarded: null } }), false);
    assert.equal(isPinnableRequest({ ...plain, sandboxMemory: { kind: 'raised' } }), false);
    assert.equal(isPinnableRequest({ ...plain, bodyHtml: '<p> </p>' }), false);
});

test('a message that Yak wrote by itself takes no part and leaves the request before in place', () => {
    const recording = { ...plain, intent: 'record_walkthrough', text: 'Record a walkthrough', authorName: 'Yak', author: { id: null } };
    const fixTurn = { ...plain, intent: 'address_review', text: 'Fix the review feedback on #214', authorName: 'Yak', author: { id: null } };

    for (const message of [recording, fixTurn, { ...recording, author: null }]) {
        assert.equal(isPinnableRequest(message), false);
        assert.equal(endsPinnedRequest(message), false);
    }
});

test('a message of a person takes part, also when only their account is stored or only their name', () => {
    assert.equal(isPinnableRequest({ ...plain, authorName: 'Yak', author: { id: 7 } }), true);
    assert.equal(isPinnableRequest({ ...plain, authorName: 'Jane Cooper', author: { id: null } }), true);
});

test('the answer to a held step is no request', () => {
    const answer = { ...plain, intent: 'held_step', bodyHtml: '<p>Go on</p>', authorName: 'Jane Cooper', author: { id: 7 } };

    assert.equal(isPinnableRequest(answer), false);
    assert.equal(endsPinnedRequest(answer), false);
});

test('a message sent after a decision still takes part', () => {
    assert.equal(isPinnableRequest({ ...plain, decision: { role: 'request' } }), true);
});

test('review feedback, a note set and an email end the request before; other messages do not', () => {
    assert.equal(endsPinnedRequest({ ...plain, review: { state: 'commented' } }), true);
    assert.equal(endsPinnedRequest({ ...plain, noteSet: { notes: [] } }), true);
    assert.equal(endsPinnedRequest({ ...plain, email: { noteHtml: '', forwarded: null } }), true);
    assert.equal(endsPinnedRequest(plain), false);
    assert.equal(endsPinnedRequest({ ...plain, answeredQuestions: { questions: [] } }), false);
    assert.equal(endsPinnedRequest({ ...plain, review: { state: 'commented' }, isRetry: true }), false);
});
