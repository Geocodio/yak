import assert from 'node:assert/strict';
import { test } from 'node:test';
import { WARM_DEBOUNCE_MS, WARM_RENEW_MS, warmAction } from './warmSandbox.ts';

const typing = (overrides = {}) => ({ repo: 'acme/app', hasText: true, isVisible: true, isSent: false, ...overrides });

test('typing in a repository asks for a sandbox once, then holds it', () => {
    assert.equal(warmAction('change', typing(), null), 'ask');
    assert.equal(warmAction('change', typing(), 'acme/app'), 'none');
});

test('nothing is asked without text or without a repository', () => {
    assert.equal(warmAction('change', typing({ hasText: false }), null), 'none');
    assert.equal(warmAction('change', typing({ repo: null }), null), 'none');
});

test('clearing the text or the repository releases the sandbox at once', () => {
    assert.equal(warmAction('change', typing({ hasText: false }), 'acme/app'), 'release');
    assert.equal(warmAction('change', typing({ repo: null }), 'acme/app'), 'release');
});

test('another repository asks for a new sandbox; the server lets the old one go', () => {
    assert.equal(warmAction('change', typing({ repo: 'acme/api' }), 'acme/app'), 'ask');
});

test('the renewal keeps a held lease only while the tab is visible', () => {
    assert.equal(warmAction('tick', typing(), 'acme/app'), 'ask');
    assert.equal(warmAction('tick', typing({ isVisible: false }), 'acme/app'), 'none');
    assert.equal(warmAction('tick', typing(), null), 'none');
});

test('coming back with text asks again, for the held sandbox or a new one', () => {
    assert.equal(warmAction('return', typing(), 'acme/app'), 'ask');
    assert.equal(warmAction('return', typing(), null), 'ask');
    assert.equal(warmAction('return', typing({ hasText: false }), null), 'none');
});

test('a hidden tab never starts a sandbox', () => {
    assert.equal(warmAction('change', typing({ isVisible: false }), null), 'none');
});

test('leaving the page releases a held sandbox', () => {
    assert.equal(warmAction('leave', typing(), 'acme/app'), 'release');
    assert.equal(warmAction('leave', typing(), null), 'none');
});

test('a sent thread takes the sandbox: the composer forgets it and never releases or renews it', () => {
    for (const event of ['change', 'tick', 'return', 'leave']) {
        assert.equal(warmAction(event, typing({ isSent: true }), 'acme/app'), 'forget');
        assert.equal(warmAction(event, typing({ isSent: true }), null), 'none');
    }
});

test('the composer renews well inside the 60 second lease and waits for a pause in typing', () => {
    assert.ok(WARM_RENEW_MS * 2 < 60_000);
    assert.equal(WARM_DEBOUNCE_MS, 400);
});
