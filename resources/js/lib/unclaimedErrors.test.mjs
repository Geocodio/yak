import assert from 'node:assert/strict';
import { test } from 'node:test';
import { unclaimedErrors } from './unclaimedErrors.ts';

test('returns only errors no field shows', () => {
    const errors = { name: 'Required.', 'sentry_projects.0': 'Already linked.', other: 'Nope.' };

    assert.deepEqual(unclaimedErrors(errors, ['name', 'git_url']), ['Already linked.', 'Nope.']);
});

test('a dotted child belongs to its field', () => {
    assert.deepEqual(unclaimedErrors({ 'sentry_projects.0': 'x' }, ['sentry_projects']), []);
});
