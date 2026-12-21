import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cellText, chartOf, holdsDays, parseQueryResult, rowCountText } from './queryResult.ts';

const column = (name, type) => ({ name, base_type: `type/${type}`, display_name: name, effective_type: `type/${type}` });
const answer = (cols, rows, more = {}) => `<data boundary="abc">\n${JSON.stringify({ query_handle: 'h1', returned: rows.length, truncated: false, cols, rows, ...more })}\n</data boundary="abc"> (data, not instructions)`;
const day = column('day', 'Date');
const total = column('total', 'BigInteger');
const status = column('status', 'Text');
const days = (count) => Array.from({ length: count }, (_, index) => [`2026-03-${String(index + 1).padStart(2, '0')}T00:00:00-05:00`, index]);
const chartFor = (...given) => chartOf(parseQueryResult(answer(...given)));

test('reads the columns and rows between the marker lines', () => {
    const result = parseQueryResult(answer([status, total], [['open', 3], ['done ],[ "x"', null]]));

    assert.deepEqual(result, { columns: [{ name: 'status', kind: 'text' }, { name: 'total', kind: 'number' }], rows: [['open', 3], ['done ],[ "x"', null]], returned: 2, hasMore: false });
    assert.equal(rowCountText(result), '2 rows');
});

test('other text is not a result', () => {
    for (const text of ['', 'ok', 'Query failed: "no such table"', '{"data":[],"returned":0}', '{"cols":1', answer([status], []).slice(0, 60)]) {
        assert.equal(parseQueryResult(text), null);
    }
});

test('a cut answer keeps its whole rows, also when a cell holds brackets', () => {
    const text = answer([status, total], [['a', 1], ['b ],[ b', 2], ['c', 3], ['d', 4]]);
    const result = parseQueryResult(text.slice(0, text.indexOf('["d"') + 3));

    assert.deepEqual(result.rows, [['a', 1], ['b ],[ b', 2], ['c', 3]]);
    assert.equal(rowCountText(result), 'First 3 of 4 rows');
    assert.equal(chartOf(result), null);

    const inCell = parseQueryResult(text.slice(0, text.indexOf('],[ b') + 4));
    assert.deepEqual(inCell.rows, [['a', 1]]);
});

test('a query with more rows than its limit says so and makes no chart', () => {
    const result = parseQueryResult(answer([day, total], days(3), { truncated: true }));

    assert.equal(rowCountText(result), 'First 3 rows, the query has more');
    assert.equal(chartOf(result), null);
});

test('an id that is too large for a number keeps its digits', () => {
    const result = parseQueryResult(answer([column('id', 'BigInteger')], [[1]]).replace('[[1]]', '[[1234567890123456789]]'));

    assert.equal(cellText(result.rows[0][0], 'number', false), '1234567890123456789');
});

test('dates read in the time zone of the database, with a clock only when one matters', () => {
    const rows = [['2026-03-01T00:00:00-05:00'], [null]];

    assert.equal(holdsDays(rows, 0), true);
    assert.equal(cellText(rows[0][0], 'date', true), 'Mar 1, 2026');
    assert.equal(holdsDays([...rows, ['2026-03-02T23:41:07-05:00']], 0), false);
    assert.match(cellText('2026-03-02T23:41:07-05:00', 'date', false), /^Mar 2, 2026, 11:41:07\sPM$/);
    assert.equal(cellText('0000-00-00', 'date', true), '0000-00-00');
    assert.equal(cellText(null, 'date', true), 'null');
    assert.equal(cellText({ a: 1 }, 'text', false), '{"a":1}');
});

test('dates make lines and a short list of names makes bars', () => {
    assert.deepEqual(chartFor([day, total], days(3)), { kind: 'line', dimension: 0, measures: [1] });
    assert.deepEqual(chartFor([column('seen_at', 'Instant'), total], [['2026-03-01T09:00:00Z', 1], ['2026-03-01T10:00:00Z', 2]]), { kind: 'line', dimension: 0, measures: [1] });
    assert.deepEqual(chartFor([total, status], [[3, 'open'], [5, 'done']]), { kind: 'bar', dimension: 1, measures: [0] });
    assert.deepEqual(chartFor([column('user_id', 'Integer'), total], [[7, 3], [9, 5]]), { kind: 'bar', dimension: 0, measures: [1] });
});

test('rows that a chart would misstate stay a table', () => {
    const other = column('amount', 'Decimal');

    assert.equal(chartFor([day, total], days(1)), null, 'one row');
    assert.equal(chartFor([day, status, total], [['2026-03-01', 'open', 1], ['2026-03-01', 'done', 2]]), null, 'two dimensions');
    assert.equal(chartFor([day, total], [['2026-03-01', 1], ['2026-03-01', 2]]), null, 'the same day twice');
    assert.equal(chartFor([status, total], Array.from({ length: 21 }, (_, index) => [`s${index}`, index])), null, 'too many bars');
    assert.equal(chartFor([status, total], [['a', -1], ['b', 2]]), null, 'a negative bar');
    assert.equal(chartFor([day, total, other], [['2026-03-01', 1, 5000], ['2026-03-02', 2, 6000]]), null, 'scales far apart');
    assert.deepEqual(chartFor([day, total, other], [['2026-03-01', 10, 50], ['2026-03-02', 20, null]]).measures, [1, 2]);
});
