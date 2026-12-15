import assert from 'node:assert/strict';
import { test } from 'node:test';
import { endpointFor } from './endpointMatch.ts';

const endpoint = (path) => ({ method: 'GET', path, summary: '', parameters: [] });
const endpoints = [endpoint('/v2.2/parse'), endpoint('/v2.2/lists/{id}'), endpoint('/health')];

test('an exact match wins and has no hints source', () => {
    const found = endpointFor('/v2.2/parse', endpoints);
    assert.equal(found.endpoint.path, '/v2.2/parse');
    assert.equal(found.hintsFrom, null);
    assert.equal(endpointFor('/v2.2/lists/9', endpoints).endpoint.path, '/v2.2/lists/{id}');
    assert.equal(endpointFor('/health', endpoints).hintsFrom, null);
});

test('another version takes the hints of the same endpoint', () => {
    const found = endpointFor('/v1.9/parse', endpoints);
    assert.equal(found.endpoint.path, '/v2.2/parse');
    assert.equal(found.hintsFrom, 'v2.2');
    assert.equal(endpointFor('/v1.9/lists/3', endpoints).hintsFrom, 'v2.2');
});

test('a different first part that is not a version gives null', () => {
    assert.equal(endpointFor('/foo/parse', endpoints), null);
    assert.equal(endpointFor('/v1.9/nothing', endpoints), null);
    assert.equal(endpointFor('/parse', endpoints), null);
});
