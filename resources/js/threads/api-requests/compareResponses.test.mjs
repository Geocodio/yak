import assert from 'node:assert/strict';
import { test } from 'node:test';
import { baselineFor, changedHeaders, comparableBody } from './compareResponses.ts';

const response = (id, state = 'answered') => ({ id, state });
const request = (id, responses, sourceRequestId = null) => ({ id, responses, sourceRequestId });

test('the baseline is the answered response before, else the latest of the source request', () => {
    const own = request('a', [response('3'), response('2', 'failed'), response('1')]);
    assert.equal(baselineFor(own, own.responses[0], [own]).id, '1');
    assert.equal(baselineFor(own, own.responses[2], [own]), null);
    const copy = request('b', [response('9')], 'a');
    assert.equal(baselineFor(copy, copy.responses[0], [own, copy]).id, '3');
    assert.equal(baselineFor(copy, copy.responses[0], [copy]), null);
});

test('json is printed with two spaces and its key order kept', () => {
    assert.equal(comparableBody('{"b":1,"a":[1,2]}', 'application/json; charset=utf-8'), '{\n  "b": 1,\n  "a": [\n    1,\n    2\n  ]\n}');
    assert.equal(comparableBody('{"b":', 'application/json'), '{"b":');
    assert.equal(comparableBody('{"b":1}', 'text/plain'), '{"b":1}');
});

test('changed, added and missing headers are listed without the ones that differ on every send', () => {
    const before = [{ name: 'Date', value: 'a' }, { name: 'X-Request-Id', value: '1' }, { name: 'Content-Type', value: 'text/html' }, { name: 'X-Gone', value: 'g' }, { name: 'Same', value: 's' }];
    const after = [{ name: 'date', value: 'b' }, { name: 'Set-Cookie', value: 'c' }, { name: 'content-type', value: 'application/json' }, { name: 'X-New', value: 'n' }, { name: 'Same', value: 's' }];
    assert.deepEqual(changedHeaders(before, after), [
        { name: 'Content-Type', before: 'text/html', after: 'application/json' },
        { name: 'X-Gone', before: 'g', after: null },
        { name: 'X-New', before: null, after: 'n' },
    ]);
});
