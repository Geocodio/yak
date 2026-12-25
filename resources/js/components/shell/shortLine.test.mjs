import assert from 'node:assert/strict';
import test from 'node:test';
import { shortLine } from './shortLine.ts';

const cases = {
    'Checks passed · your review': 'Review',
    'You approved': 'Approved',
    'You approved · 2 optional failed': 'Approved',
    '1 of 3 sub-threads · review for you': '1 of 3',
    'Checks run on 2 pull requests': 'Checks on 2',
    'Findings open on 1 sub-thread': 'Findings on 1',
    'Fixing feedback on 2 sub-threads': 'Fixing 2',
    'Starting 2 sub-threads': 'Starting 2',
    '1 sub-thread working': '1 working',
    '2 sub-threads need you': '2 need you',
    '2 pull requests to review': '2 to review',
    'Waiting on Sam Lee': 'Sam’s turn',
    'Waits for Priya to pick a page': 'Priya’s turn',
    'Waits for Priya, Sam or Ana': 'Priya’s turn',
    'Waits for a co-owner: Priya': 'Co-owner',
    'Review by sam-lee and 2 more': 'sam-lee’s turn',
};

for (const [line, short] of Object.entries(cases)) {
    test(`"${line}" is "${short}" in a row`, () => assert.equal(shortLine(line), short));
}

test('a line it does not know stays whole', () => {
    for (const line of ['Failed', 'Waits for you', 'Waits for a person', 'Priya Shah asks for access', '2 briefs to review']) {
        assert.equal(shortLine(line), line);
    }
});
