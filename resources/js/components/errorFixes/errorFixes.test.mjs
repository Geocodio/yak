import assert from 'node:assert/strict';
import { test } from 'node:test';
import { NO_ERROR_FILTERS, closable, countErrors, filterErrors, ownerWords, quietKinds, reposOf, sortErrors, unclaimed } from './errorFixes.ts';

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

const row = (section, repo = 'acme/api', errorKind = 'alert', errorOwner = null) => ({ section, repo, errorKind, errorOwner });
const errors = {
    rows: [row('asks'), row('look', 'acme/api', 'check'), row('ready', 'acme/web'), row('done', 'acme/docs')],
    quiet: [quiet('a', 'check'), quiet('b', 'alert', null, 'acme/old')],
    quietCount: 5,
};

test('only an error without an owner that a person must act on counts as unclaimed', () => {
    const rows = [row('asks'), row('look'), row('ready'), row('working'), row('done'), row('asks', 'acme/api', 'alert', { name: 'Sam Lee', isYou: false }), { ...row('look'), snoozedUntil: '2026-03-02T09:00:00Z' }];

    assert.deepEqual(unclaimed(rows).map(({ section }) => section), ['asks', 'look', 'ready']);
});

test('the filters narrow the errors together, and a section leaves the threads with nothing to merge out', () => {
    const { rows, quiet: left, quietCount } = filterErrors(errors, { section: null, repo: 'acme/api', kind: 'check' });

    assert.deepEqual([rows.map(({ section }) => section), left.length, quietCount], [['look'], 0, 0]);
    assert.equal(filterErrors(errors, { ...NO_ERROR_FILTERS, section: 'asks' }).quiet.length, 0);
    assert.equal(filterErrors(errors, NO_ERROR_FILTERS).quietCount, 5);
});

test('a repository counts its open work, unless a section is picked', () => {
    assert.equal(countErrors(errors, NO_ERROR_FILTERS), 3);
    assert.equal(countErrors(errors, { ...NO_ERROR_FILTERS, section: 'done' }), 1);
    assert.equal(countErrors(errors, { ...NO_ERROR_FILTERS, section: 'nothing' }), 5);
    assert.equal(countErrors(errors, { ...NO_ERROR_FILTERS, section: 'nothing', repo: 'acme/old' }), 1);
    assert.deepEqual(reposOf(errors), ['acme/api', 'acme/web', 'acme/old']);
});

test('threads with nothing to merge are listed by what started them, and a teammate closes their own', () => {
    const list = [quiet('a', 'alert'), quiet('p', 'preview', { name: 'Sam Lee', isYou: false }), quiet('b', 'alert', { name: 'Jane Cooper', isYou: true })];

    assert.deepEqual(quietKinds(list).map(({ kind, errors }) => [kind, errors.length]), [['preview', 1], ['alert', 2]]);
    assert.deepEqual(closable(list).map(({ id }) => id), ['a', 'b']);
});
