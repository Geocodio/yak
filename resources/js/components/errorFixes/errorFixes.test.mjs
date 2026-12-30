import assert from 'node:assert/strict';
import { test } from 'node:test';
import { closable, ownerWords, quietKinds, repoCounts, sortErrors } from './errorFixes.ts';

const quiet = (id, kind, owner = null, repo = 'acme/web') => ({ id, title: id, repo, kind, at: null, owner });

test('questions come first, and the newest stays first within a section', () => {
    const rows = [{ id: 'fix', section: 'ready' }, { id: 'works', section: 'working' }, { id: 'asks', section: 'asks' }, { id: 'older fix', section: 'ready' }, { id: 'failed', section: 'look' }];

    assert.deepEqual(sortErrors(rows).map(({ id }) => id), ['asks', 'failed', 'fix', 'older fix', 'works']);
});

test('the owner of an error is you, a teammate by first name, or nobody', () => {
    assert.equal(ownerWords({ name: 'Jane Cooper', isYou: true }), 'Yours');
    assert.equal(ownerWords({ name: 'Sam Lee', isYou: false }), 'Sam has it');
    assert.equal(ownerWords(null), null);
});

test('a repository counts its open errors, not the ones that are fixed', () => {
    const rows = [{ repo: 'acme/api', section: 'ready' }, { repo: 'acme/api', section: 'done' }];

    assert.deepEqual(repoCounts({ rows, quiet: [quiet('a', 'check'), quiet('b', 'alert')], quietCount: 2 }), [{ repo: 'acme/web', count: 2 }, { repo: 'acme/api', count: 1 }]);
});

test('threads with nothing to merge are listed by what started them, and a teammate closes their own', () => {
    const list = [quiet('a', 'alert'), quiet('p', 'preview', { name: 'Sam Lee', isYou: false }), quiet('b', 'alert', { name: 'Jane Cooper', isYou: true })];

    assert.deepEqual(quietKinds(list).map(({ kind, errors }) => [kind, errors.length]), [['preview', 1], ['alert', 2]]);
    assert.deepEqual(closable(list).map(({ id }) => id), ['a', 'b']);
});
