import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fillPath, pathParameters, splitPath } from './requestPath.ts';

test('a typed query string moves into parameter rows', () => {
    assert.deepEqual(splitPath('/v2/geocode?q=1%20Main+St&flag&q=b#top'), {
        path: '/v2/geocode',
        parameters: [
            { name: 'q', value: '1 Main St', isOn: true },
            { name: 'flag', value: '', isOn: true },
            { name: 'q', value: 'b', isOn: true },
        ],
    });
    assert.deepEqual(splitPath('/v2/geocode'), { path: '/v2/geocode', parameters: [] });
});

test('path parameters are listed once and filled', () => {
    assert.deepEqual(pathParameters('/lists/{id}/files/{id}/{name}'), ['id', 'name']);
    assert.equal(fillPath('/lists/{id}/files/{name}', { id: '12', name: 'a b' }), '/lists/12/files/a%20b');
    assert.equal(fillPath('/lists/{id}', { id: '' }), '/lists/{id}');
});
