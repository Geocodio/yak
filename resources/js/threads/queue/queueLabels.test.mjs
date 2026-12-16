import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pauseLine, previewLine, requestsWaiting, waitedLabel, waitedSentence } from './queueLabels.ts';

test('waited durations in whole minutes, then hours and minutes', () => {
    assert.equal(waitedLabel(59), 'under a minute');
    assert.equal(waitedLabel(60), '1m');
    assert.equal(waitedLabel(180), '3m');
    assert.equal(waitedLabel(3900), '1h 5m');
    assert.equal(waitedLabel(7200), '2h');
});

test('the waited sentence of the handover line', () => {
    assert.equal(waitedSentence(30), 'waited under a minute');
    assert.equal(waitedSentence(180), 'waited 3m in the queue');
});

test('the pause line comes from the server label, neutral without shared work', () => {
    const by = { id: 1, name: 'Priya Nair', firstName: 'Priya', initials: 'PN', avatarUrl: null, colour: 1 };
    assert.equal(pauseLine({ reason: 'stopped', label: 'Paused by Priya', by, at: null, canResume: true }, true), 'Paused by Priya');
    assert.equal(pauseLine({ reason: 'stopped', label: 'Paused by Priya', by, at: null, canResume: true }, false), 'Paused');
    assert.equal(pauseLine({ reason: 'failed', label: 'Paused: the last turn failed', by: null, at: null, canResume: true }, false), 'Paused: the last turn failed');
});

test('requests waiting, singular and plural', () => {
    assert.equal(requestsWaiting(1), '1 request waiting');
    assert.equal(requestsWaiting(3), '3 requests waiting');
});

test('a waiting message previews as one line of plain text', () => {
    assert.equal(previewLine('**Redirects**: the new check finds `8` broken redirects\nmore'), 'Redirects: the new check finds 8 broken redirects');
    assert.equal(previewLine('- Use _the_ [docs](https://example.com) for snake_case names'), 'Use the docs for snake_case names');
    assert.equal(previewLine('## Heading'), 'Heading');
    assert.equal(previewLine('2 * 3 = 6'), '2 * 3 = 6');
});
