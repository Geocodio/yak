import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardSummary, cardTitle, comparisonText, differenceOf, shownText } from './requestsCard.ts';

const line = (expectedStatus, status) => ({ expectedStatus, status });

test('the title counts the requests', () => {
    assert.equal(cardTitle(1), '1 API request');
    assert.equal(cardTitle(3), '3 API requests');
});

test('the summary names how many missed their status, and a code change wins', () => {
    assert.equal(cardSummary([line(200, 200), line(422, 422)], false), 'All gave the expected status');
    assert.equal(cardSummary([line(200, 200), line(422, 200), line(200, null)], false), '2 did not give the expected status');
    assert.equal(cardSummary([line(200, 500)], true), 'Sent before the last code change');
});

test('a line that differs says what it expected and got', () => {
    assert.equal(differenceOf(line(422, 200)), 'Expected 422, got 200');
    assert.equal(differenceOf(line(200, null)), 'Expected 200, got no answer');
    assert.equal(differenceOf(line(200, 200)), null);
});

test('the comparison and the shown values read as the spec says', () => {
    assert.equal(comparisonText('same'), 'Same response as before the change');
    assert.equal(comparisonText('changed'), 'The response changed');
    assert.equal(shownText({ path: 'data.0.status', value: 'shipped', isUnknown: false }), 'status: shipped');
    assert.equal(shownText({ path: 'data.0.total', value: null, isUnknown: false }), 'data.0.total is not in the response');
    assert.equal(shownText({ path: 'data.0.total', value: null, isUnknown: true }), 'total: not shown, the body was cut or is not JSON');
});
