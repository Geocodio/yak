import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { curlFor, parseCurl } from './curlCommand.ts';

test('text that is not curl gives null', () => {
    assert.equal(parseCurl('hello world'), null);
    assert.equal(parseCurl('curl -s'), null);
});

test('a plain get keeps its host, path and parameters apart', () => {
    const parsed = parseCurl("curl 'https://api.example.test/v1/orders?q=1%20Main&limit=1'");
    assert.equal(parsed.host, 'api.example.test');
    assert.equal(parsed.draft.method, 'GET');
    assert.equal(parsed.draft.path, '/v1/orders');
    assert.deepEqual(parsed.draft.parameters, [
        { name: 'q', value: '1 Main', isOn: true },
        { name: 'limit', value: '1', isOn: true },
    ]);
});

test('flags, quotes and line continuations', () => {
    const parsed = parseCurl(`curl -sS --request PUT \\
  --url "https://api.example.test/v1/customers/4" \\
  -H 'Content-Type: application/json' -H "X-Trace: a:b" \\
  --data-raw '{"name":"it'\\''s"}' --compressed -o out.json`);
    assert.equal(parsed.draft.method, 'PUT');
    assert.equal(parsed.draft.path, '/v1/customers/4');
    assert.deepEqual(parsed.draft.headers, [
        { name: 'Content-Type', value: 'application/json', isOn: true },
        { name: 'X-Trace', value: 'a:b', isOn: true },
    ]);
    assert.equal(parsed.draft.body, `{"name":"it's"}`);
});

test('data without a method means POST, -X wins, and every data flag is read', () => {
    for (const flag of ['-d', '--data-raw', '--data-binary']) {
        const parsed = parseCurl(`curl ${flag} 'a=1' /v1/search`);
        assert.equal(parsed.draft.method, 'POST');
        assert.equal(parsed.draft.body, 'a=1');
        assert.equal(parsed.host, null);
        assert.equal(parsed.draft.path, '/v1/search');
    }
    assert.equal(parseCurl("curl -X PATCH -d 'a=1' /v1/search").draft.method, 'PATCH');
    assert.equal(parseCurl('curl -XDELETE /v1/search').draft.method, 'DELETE');
});

test('-u becomes a basic authorization header', () => {
    const parsed = parseCurl('curl -u user:pass https://api.example.test/x');
    assert.deepEqual(parsed.draft.headers, [{ name: 'Authorization', value: `Basic ${Buffer.from('user:pass').toString('base64')}`, isOn: true }]);
});

test('glued short flags, --json and --data-urlencode never become the url', () => {
    const parsed = parseCurl(`curl -XPOST -H'X-A: b' -d'a=1' /v1/search`);
    assert.equal(parsed.draft.method, 'POST');
    assert.deepEqual(parsed.draft.headers, [{ name: 'X-A', value: 'b', isOn: true }]);
    assert.equal(parsed.draft.body, 'a=1');
    const json = parseCurl(`curl --json '{"a":1}' /v1/search`);
    assert.equal(json.draft.path, '/v1/search');
    assert.equal(json.draft.method, 'POST');
    assert.equal(json.draft.body, '{"a":1}');
    assert.deepEqual(json.draft.headers.map((row) => row.name), ['Content-Type', 'Accept']);
    const encoded = parseCurl(`curl --data-urlencode 'q=a b' /v1/search`);
    assert.equal(encoded.draft.path, '/v1/search');
    assert.equal(encoded.draft.body, 'q=a b');
});

test('-u with non-Latin1 text does not throw', () => {
    const parsed = parseCurl('curl -u "user:pässwörd€" /x');
    assert.equal(parsed.draft.headers[0].value, `Basic ${Buffer.from('user:pässwörd€').toString('base64')}`);
});

const draft = { method: 'POST', path: '/v1/orders', parameters: [{ name: 'q', value: "it's", isOn: true }, { name: 'off', value: '1', isOn: false }], headers: [{ name: 'Content-Type', value: 'application/json', isOn: true }], body: `{"a":"it's"}`, keyLabel: 'test' };

test('curlFor gives a body with a single quote back unchanged through a shell', () => {
    const command = curlFor(draft, 3000, { label: 'test', placement: 'bearer', name: null });
    const printed = execFileSync('sh', ['-c', command.replace(/^curl/, "printf '%s\\n'")]).toString().split('\n');
    assert.equal(printed[printed.indexOf('--data-raw') + 1], draft.body);
    assert.ok(printed.includes("http://localhost:3000/v1/orders?q=it's"));
});

test('curlFor uses $API_KEY and never a key value', () => {
    const run = (key, parameters = draft.parameters) => execFileSync('sh', ['-c', curlFor({ ...draft, parameters }, 3000, key).replace(/^curl/, "printf '%s\\n'")], { env: { API_KEY: 'SECRET' } }).toString();
    assert.match(run({ label: 'test', placement: 'bearer', name: null }), /Authorization: Bearer SECRET/);
    assert.match(run({ label: 'test', placement: 'header', name: 'X-Api-Key' }), /X-Api-Key: SECRET/);
    assert.match(run({ label: 'test', placement: 'basic', name: null }), /^-u\nSECRET$/m);
    assert.match(run({ label: 'test', placement: 'query', name: 'api_key' }), /&api_key=SECRET/);
    assert.match(run({ label: 'test', placement: 'query', name: 'api_key' }, []), /\/v1\/orders\?api_key=SECRET/);
    assert.match(curlFor(draft, 3000, { label: 'test', placement: 'bearer', name: null }), /\$API_KEY/);
    assert.doesNotMatch(run(null), /SECRET/);
});

test('curlFor quotes the method and turns globbing off', () => {
    const command = curlFor({ ...draft, method: "PO'ST", path: '/v2/a[1]{2}' }, 3000, null);
    assert.match(command, /^curl -g /);
    const printed = execFileSync('sh', ['-c', command.replace(/^curl/, "printf '%s\\n'")]).toString().split('\n');
    assert.equal(printed[printed.indexOf('-X') + 1], "PO'ST");
});
