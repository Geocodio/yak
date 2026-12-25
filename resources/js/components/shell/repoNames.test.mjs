import assert from 'node:assert/strict';
import test from 'node:test';
import { repoNamer } from './repoNames.ts';

test('a repository shows without its owner', () => {
    const nameOf = repoNamer(['acme/app', 'acme/app', 'acme/docs']);

    assert.equal(nameOf('acme/app'), 'app');
    assert.equal(nameOf('acme/docs'), 'docs');
    assert.equal(nameOf('plain'), 'plain');
});

test('two repositories of one name keep their owners, and the others do not', () => {
    const nameOf = repoNamer(['acme/app', 'jane/app', 'Acme/docs', 'acme/docs']);

    assert.equal(nameOf('acme/app'), 'acme/app');
    assert.equal(nameOf('jane/app'), 'jane/app');
    assert.equal(nameOf('acme/docs'), 'docs');
});
