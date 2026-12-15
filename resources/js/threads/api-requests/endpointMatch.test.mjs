import assert from 'node:assert/strict';
import { test } from 'node:test';
import { endpointFor } from './endpointMatch.ts';

const endpoint = (path) => ({ method: 'GET', path, summary: '', parameters: [] });
const endpoints = [endpoint('/v1.2/search'), endpoint('/v1.2/customers/{id}'), endpoint('/health')];

test('an exact match wins and has no hints source', () => {
    const found = endpointFor('/v1.2/search', endpoints);
    assert.equal(found.endpoint.path, '/v1.2/search');
    assert.equal(found.hintsFrom, null);
    assert.equal(endpointFor('/v1.2/customers/9', endpoints).endpoint.path, '/v1.2/customers/{id}');
    assert.equal(endpointFor('/health', endpoints).hintsFrom, null);
});

test('another version takes the hints of the same endpoint', () => {
    const found = endpointFor('/v1.1/search', endpoints);
    assert.equal(found.endpoint.path, '/v1.2/search');
    assert.equal(found.hintsFrom, 'v1.2');
    assert.equal(endpointFor('/v1.1/customers/3', endpoints).hintsFrom, 'v1.2');
});

test('a different first part that is not a version gives null', () => {
    assert.equal(endpointFor('/foo/parse', endpoints), null);
    assert.equal(endpointFor('/v1.9/nothing', endpoints), null);
    assert.equal(endpointFor('/parse', endpoints), null);
});
