import assert from 'node:assert/strict';
import { test } from 'node:test';
import { leadingRepo, repositoryMix } from './repositoryMix.ts';

const priv = (repo) => ({ repo, isPublic: false });
const pub = (repo) => ({ repo, isPublic: true });

test('private repos only are private', () => {
    assert.deepEqual(repositoryMix([priv('acme/app'), priv('acme/api')]), { kind: 'private', publicRepo: null });
    assert.deepEqual(repositoryMix([]), { kind: 'private', publicRepo: null });
});

test('one public repo alone is public', () => {
    assert.deepEqual(repositoryMix([pub('acme/cli')]), { kind: 'public', publicRepo: 'acme/cli' });
});

test('a public repo next to a private one is mixed, whichever comes first', () => {
    assert.deepEqual(repositoryMix([priv('acme/app'), pub('acme/cli')]), { kind: 'mixed', publicRepo: 'acme/cli' });
    assert.deepEqual(repositoryMix([pub('acme/cli'), priv('acme/app')]), { kind: 'mixed', publicRepo: 'acme/cli' });
});

test('two public repos need a thread each', () => {
    assert.deepEqual(repositoryMix([pub('acme/cli'), priv('acme/app'), pub('acme/sdk')]), { kind: 'several_public', publicRepo: 'acme/cli' });
});

test('the first private repo leads a mixed thread, and every other thread keeps its primary', () => {
    assert.equal(leadingRepo('acme/cli', [pub('acme/cli'), priv('acme/app'), priv('acme/api')]), 'acme/app');
    assert.equal(leadingRepo('acme/app', [priv('acme/app'), pub('acme/cli')]), 'acme/app');
    assert.equal(leadingRepo('acme/cli', [pub('acme/cli')]), 'acme/cli');
    assert.equal(leadingRepo('acme/cli', [pub('acme/cli'), pub('acme/sdk')]), 'acme/cli');
    assert.equal(leadingRepo('workspace', [pub('acme/cli'), priv('acme/app')]), 'workspace');
});
