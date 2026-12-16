import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { baselineFor, changedHeaders, comparableBody, readableBody } from './compareResponses.ts';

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

test('json is printed with two spaces and its keys sorted', () => {
    assert.equal(comparableBody('{"b":1,"a":[1,2]}', 'application/json; charset=utf-8'), '{\n  "a": [\n    1,\n    2\n  ],\n  "b": 1\n}');
    assert.equal(comparableBody('{"b":{"y":1,"x":2},"a":0}', 'application/json'), comparableBody('{"a":0,"b":{"x":2,"y":1}}', 'application/json'));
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

// The server decides the same way: tests/Feature/Threads/Api/ApiRequestCardsTest.php reads this file too.
const cases = JSON.parse(readFileSync(new URL('../../../../tests/Fixtures/api-response-comparisons.json', import.meta.url), 'utf8'));

for (const { name, first, second, isSame } of cases) {
    test(`the same response as the server says: ${name}`, () => {
        const isSameHere = first.status === second.status && comparableBody(first.body, first.type) === comparableBody(second.body, second.type);
        assert.equal(isSameHere, isSame);
    });
}

test('a json body nested too deep to indent is shown as sent', () => {
    const deep = `${'['.repeat(65)}1${']'.repeat(65)}`;
    assert.equal(readableBody(deep, 'application/json'), deep);
    assert.equal(readableBody(`${'['.repeat(64)}1${']'.repeat(64)}`, 'application/json').split('\n').length, 129);
});

test('a json body is indented with every value and key as the app sent it', () => {
    assert.equal(readableBody('{"b":1,"a":"x\\/y"}', 'application/json'), '{\n  "b": 1,\n  "a": "x\\/y"\n}');
    assert.equal(readableBody('{"id":1234567890123456789,"p":1.50,"2":[],"q":{ },"s":"a, {b}: \\"c\\""}', 'application/json'), '{\n  "id": 1234567890123456789,\n  "p": 1.50,\n  "2": [],\n  "q": {},\n  "s": "a, {b}: \\"c\\""\n}');
    assert.equal(readableBody('{"a":"x\\" , y"}', 'application/json'), '{\n  "a": "x\\" , y"\n}');
    assert.equal(readableBody('{"cut":', 'application/json'), '{"cut":');
    assert.equal(readableBody('<p>{"a":1}</p>', 'text/html'), '<p>{"a":1}</p>');
});
