import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isTextType, responseExtension } from './responseFile.ts';

test('the extension follows the content type', () => {
    assert.equal(responseExtension('application/json; charset=utf-8'), 'json');
    assert.equal(responseExtension('application/problem+json'), 'json');
    assert.equal(responseExtension('text/html'), 'html');
    assert.equal(responseExtension('application/xml'), 'xml');
    assert.equal(responseExtension('text/csv'), 'csv');
    assert.equal(responseExtension('text/plain'), 'txt');
    assert.equal(responseExtension(null), 'txt');
});

test('images and other binary types are not text', () => {
    assert.equal(isTextType('image/png'), false);
    assert.equal(isTextType('application/octet-stream'), false);
    assert.equal(isTextType('application/pdf'), false);
    assert.equal(isTextType('text/html; charset=utf-8'), true);
    assert.equal(isTextType('application/json'), true);
    assert.equal(isTextType(null), true);
});
