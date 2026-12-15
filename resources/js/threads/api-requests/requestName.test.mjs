import assert from 'node:assert/strict';
import { test } from 'node:test';
import { requestName } from './requestName.ts';

const draft = (parameters, keyLabel = 'test', path = '/v2/geocode') => ({ method: 'GET', path, parameters, headers: [], body: '', keyLabel });
const on = (name, value) => ({ name, value, isOn: true });

test('the name is the path and what is set', () => {
    assert.equal(requestName(draft([on('min_accuracy', '0.5')])), '/v2/geocode, min_accuracy 0.5');
});

test('a request without a key says so', () => {
    assert.equal(requestName(draft([on('min_accuracy', '0.5')], null)), '/v2/geocode, min_accuracy 0.5, no key');
});

test('long values and switched off rows are left out', () => {
    const long = 'x'.repeat(31);
    assert.equal(requestName(draft([on('q', long), { name: 'limit', value: '1', isOn: false }, on('limit', '2')])), '/v2/geocode, limit 2');
    assert.equal(requestName(draft([on('q', 'x'.repeat(30)), on('fields', '')])), `/v2/geocode, q ${'x'.repeat(30)}, fields`);
});

test('the name is at most 80 characters', () => {
    const name = requestName(draft(Array.from({ length: 20 }, (_, index) => on(`parameter_${index}`, 'value'))));
    assert.equal(name.length, 80);
});
