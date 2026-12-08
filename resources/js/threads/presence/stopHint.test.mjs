import assert from 'node:assert/strict';
import { test } from 'node:test';
import { stopHint } from './stopHint.ts';

const v = (id, name) => ({ id, name, firstName: name.split(' ')[0], initials: 'XX', avatarUrl: null, colour: null });
const priya = v(1, 'Priya Nair');
const jonas = v(2, 'Jonas Lund');

test('no hint when the layer is off', () => {
    assert.equal(stopHint({ requester: jonas, others: [], myId: 1, isLayerOn: false }), null);
});

test('names the requester and who is here', () => {
    assert.deepEqual(stopHint({ requester: jonas, others: [jonas, priya], myId: 3, isLayerOn: true }), ["Stops Claude's work for Jonas", 'Jonas and Priya are here']);
});

test('says it is my own work', () => {
    assert.deepEqual(stopHint({ requester: priya, others: [jonas], myId: 1, isLayerOn: true }), ["Stops Claude's work for you", 'Jonas is here']);
});

test('names the requester when nobody else is here', () => {
    assert.deepEqual(stopHint({ requester: jonas, others: [], myId: 1, isLayerOn: true }), ["Stops Claude's work for Jonas"]);
});

test('falls back when the requester is unknown', () => {
    assert.deepEqual(stopHint({ requester: null, others: [priya], myId: 3, isLayerOn: true }), ["Stops Claude's current work", 'Priya is here']);
});
