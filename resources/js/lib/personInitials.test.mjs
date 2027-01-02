import assert from 'node:assert/strict';
import { test } from 'node:test';
import { personInitials } from './personInitials.ts';

test('takes the first and the last word of a name', () => {
    assert.deepEqual(['ada lovelace', 'Ada King Lovelace', ' grace ', 'Émile Zola', '  '].map(personInitials), ['AL', 'AL', 'G', 'ÉZ', '?']);
});
