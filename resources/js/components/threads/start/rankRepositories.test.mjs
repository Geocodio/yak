import assert from 'node:assert/strict';
import { test } from 'node:test';
import { rankRepositories } from './rankRepositories.ts';

const repos = ['geocodio/api', 'geocodio/geocodio-docs', 'geocodio/geocodio', 'geocodio/yak', 'acme/geocodio-sdk', 'acme/site'];

test('the repository named like the query comes first, before others of the same owner', () => {
    assert.deepEqual(rankRepositories(repos, 'geocodio'), ['geocodio/geocodio', 'acme/geocodio-sdk', 'geocodio/geocodio-docs', 'geocodio/api', 'geocodio/yak']);
});

test('matching ignores case and surrounding spaces', () => {
    assert.equal(rankRepositories(repos, '  YAK ')[0], 'geocodio/yak');
});

test('a whole slug matches exactly, and an owner prefix lists that owner', () => {
    assert.deepEqual(rankRepositories(repos, 'acme/site'), ['acme/site']);
    assert.deepEqual(rankRepositories(repos, 'acme/'), ['acme/site', 'acme/geocodio-sdk']);
});

test('a word inside the name matches before a plain substring', () => {
    assert.deepEqual(rankRepositories(['acme/xdocs', 'acme/site-docs'], 'docs'), ['acme/site-docs', 'acme/xdocs']);
});

test('an empty query keeps the order, and no match gives nothing', () => {
    assert.deepEqual(rankRepositories(repos, ''), repos);
    assert.deepEqual(rankRepositories(repos, 'zzz'), []);
});
