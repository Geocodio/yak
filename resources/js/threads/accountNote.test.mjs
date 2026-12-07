import assert from 'node:assert/strict';
import { test } from 'node:test';
import { accountNote } from './accountNote.ts';

const account = { name: 'Team token', kind: 'setup_token', isYours: false, ownerName: null, isShared: false };

test('a thread with one person keeps the setup token note', () => {
    assert.equal(accountNote({ ...account, ownerName: 'Priya Nair' }), 'Setup token. Fixed for this thread.');
});

test('a shared thread on your own account says so', () => {
    assert.equal(accountNote({ ...account, isShared: true, isYours: true, ownerName: 'Jonas Lund' }), 'Runs on your Claude account. Requests from everyone use it.');
});

test('a shared thread on another person\'s account names their first name', () => {
    assert.equal(accountNote({ ...account, isShared: true, ownerName: 'Priya Nair' }), "Runs on Priya's Claude account. Requests from everyone use it.");
});

test('a first name ending in s still takes an apostrophe s', () => {
    assert.equal(accountNote({ ...account, isShared: true, ownerName: 'Chris Example' }), "Runs on Chris's Claude account. Requests from everyone use it.");
});

test('a shared thread on an account with no owner says it is shared', () => {
    assert.equal(accountNote({ ...account, isShared: true }), 'Runs on a shared Claude account.');
});
