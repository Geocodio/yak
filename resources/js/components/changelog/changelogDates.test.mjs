import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isNewSince, lastVisitIndex } from './changelogDates.ts';

const at = (releasedAt) => ({ releasedAt });
const day = (...dates) => ({ features: dates.map(at), fixes: [] });
const visit = '2026-12-11T09:00:00+00:00';

test('an entry is new only when it came out after a last visit', () => {
    assert.equal(isNewSince(at('2026-12-12T00:00:00+00:00'), visit), true);
    assert.equal(isNewSince(at('2026-12-10T00:00:00+00:00'), visit), false);
    assert.equal(isNewSince(at(visit), visit), false);
    assert.equal(isNewSince(at('2026-12-12T00:00:00+00:00'), null), false);
});

test('the last visit line sits above the first day older than the visit, after a newer one', () => {
    assert.equal(lastVisitIndex([day('2026-12-12T00:00:00Z'), day('2026-12-10T00:00:00Z')], visit), 1);
    assert.equal(lastVisitIndex([day('2026-12-10T00:00:00Z')], visit), null);
    assert.equal(lastVisitIndex([day('2026-12-12T00:00:00Z')], visit), null);
    assert.equal(lastVisitIndex([day('2026-12-12T00:00:00Z'), day('2026-12-10T00:00:00Z')], null), null);
});

test('an empty day never holds the line', () => {
    assert.equal(lastVisitIndex([day('2026-12-12T00:00:00Z'), day(), day('2026-12-10T00:00:00Z')], visit), 2);
});
