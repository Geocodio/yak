import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pageAfterProxyBounce } from './proxyBounce.ts';

const current = new URL('https://t-demo.example.test/');
const requested = new URL('https://t-demo.example.test/threads/abc');
const wake = new URL('https://t-demo.example.test/internal/threads/preview/wake');

test('a reload at an internal endpoint goes to the page the person asked for', () => {
    assert.equal(pageAfterProxyBounce(wake, requested, current).href, requested.href);
});

test('a background reload bent to an internal endpoint is skipped, so a poll never reloads the page', () => {
    assert.equal(pageAfterProxyBounce(wake, null, current), 'skip');
});

test('any other reload is left alone', () => {
    assert.equal(pageAfterProxyBounce(new URL('https://t-demo.example.test/login'), requested, current), 'leave');
    assert.equal(pageAfterProxyBounce(new URL('https://other.example.test/internal/x'), requested, current), 'leave');
});
