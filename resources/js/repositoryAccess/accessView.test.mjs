import assert from 'node:assert/strict';
import { test } from 'node:test';
import { accessView, viewInApp } from './accessView.ts';

const access = (state, over = {}) => ({ state, login: state === 'not_connected' ? null : 'jane-cooper', readAt: null, canConnect: true, ...over });
const run = (status, over = {}) => ({ id: 1, kind: 'github.connect', status, message: null, result: null, startedAt: new Date().toISOString(), finishedAt: status === 'pending' ? null : new Date().toISOString(), ...over });
const view = (input) => accessView({ hasRepositories: false, ...input });

test('nothing stands in the way of a person with repositories, and guests see nothing', () => {
    for (const state of ['ready', 'late', 'reading', 'unreachable']) {
        assert.equal(view({ access: access(state), hasRepositories: true }), null);
    }
    assert.equal(view({ access: null }), null);
});

test('without a GitHub account the card always asks for one', () => {
    assert.deepEqual(view({ access: access('not_connected') }), { kind: 'connect' });
    assert.deepEqual(view({ access: access('not_connected'), hasRepositories: true }), { kind: 'connect' });
    assert.deepEqual(view({ access: access('not_connected', { canConnect: false }) }), { kind: 'sign_in_missing' });
});

test('an app sends the person to the browser in place of every button that connects', () => {
    for (const kind of ['connect', 'reconnect', 'cancelled', 'failed', 'taken']) {
        assert.deepEqual(viewInApp({ kind }), { kind: 'use_browser' });
    }
    for (const kind of ['connecting', 'sign_in_missing', 'reading', 'unreachable', 'empty']) {
        assert.deepEqual(viewInApp({ kind }), { kind });
    }
});

test('coming back from GitHub shows how it went', () => {
    const connect = (connectRun, connectError) => view({ access: access('not_connected'), connectRun, connectError });
    assert.deepEqual(connect(run('pending', { message: 'Reading your GitHub account' })), { kind: 'connecting', step: 'Reading your GitHub account' });
    assert.deepEqual(connect(run('done')), { kind: 'connecting', step: null });
    assert.deepEqual(connect(null, 'error=access_denied'), { kind: 'cancelled' });
    assert.equal(connect(null, 'error=invalid_state').kind, 'failed');
    assert.deepEqual(connect(run('failed', { message: 'GitHub did not accept the sign-in. Try again.' })), { kind: 'failed', message: 'GitHub did not accept the sign-in. Try again.' });
    assert.deepEqual(connect(run('failed', { result: { taken: { name: 'Sam Lee', login: 'sam-lee' } } })), { kind: 'taken', name: 'Sam Lee', login: 'sam-lee' });
});

test('a new try replaces the reason of the last one', () => {
    assert.equal(view({ access: access('not_connected'), connectRun: run('pending'), connectError: 'error=access_denied' }).kind, 'connecting');
});

test('somebody who disconnected can connect again', () => {
    assert.deepEqual(view({ access: access('not_connected'), connectRun: run('done', { finishedAt: new Date(Date.now() - 60_000).toISOString() }) }), { kind: 'connect' });
});

test('a connected person without repositories learns why', () => {
    assert.deepEqual(view({ access: access('ready') }), { kind: 'empty', login: 'jane-cooper' });
    assert.deepEqual(view({ access: access('late') }), { kind: 'empty', login: 'jane-cooper' });
    assert.deepEqual(view({ access: access('reading') }), { kind: 'reading' });
    assert.deepEqual(view({ access: access('unreachable') }), { kind: 'unreachable' });
});
