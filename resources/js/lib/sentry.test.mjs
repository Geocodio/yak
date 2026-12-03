import assert from 'node:assert/strict';
import { test } from 'node:test';
import { scrubEvent } from './sentry.ts';

test('drops the Referer and every other header, keeping url and method', () => {
    const event = scrubEvent({
        request: { url: 'https://yak.test/threads/1?token=abc#x', method: 'GET', headers: { Referer: 'https://yak.test/s?t=1', 'User-Agent': 'x' }, query_string: 't=1' },
    });

    assert.deepEqual(event.request, { url: 'https://yak.test/threads/1', method: 'GET' });
});

test('strips query strings from URLs inside an exception message', () => {
    const event = scrubEvent({ exception: { values: [{ value: 'Failed to load https://yak.test/p?sig=secret and /threads/9?x=1 now' }] } });

    assert.equal(event.exception.values[0].value, 'Failed to load https://yak.test/p and /threads/9 now');
});

test('redacts a public artifact token in a fetch breadcrumb', () => {
    const event = scrubEvent({ breadcrumbs: [{ category: 'fetch', data: { url: 'https://yak.test/artifacts/public/AbC123tokenValue?x=1', status_code: 404 } }] });

    assert.deepEqual(event.breadcrumbs[0].data, { url: 'https://yak.test/artifacts/public/[token]', status_code: 404 });
});
