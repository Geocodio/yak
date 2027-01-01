import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupProjects } from './projectSearch.ts';

const project = (id, name, more = {}) => ({ id, name, tone: 0, isClosed: false, isPinned: false, linearNumber: null, linearName: null, openThreadCount: 0, issueKeys: [], ...more });
const projects = [
    project('a', 'Checkout redesign'),
    project('b', 'Usage billing', { linearNumber: 'P-ENG-15', issueKeys: ['ENG-214'] }),
    project('c', 'Help center', { isPinned: true }),
    project('d', 'Old checkout', { isClosed: true }),
];
const linear = [{ id: 'l1', name: 'Newsletter', url: null, statusType: 'started' }];
const ids = (rows) => rows.map((row) => row.id);

test('yours, pinned ones too, come apart from the rest, and closed ones stand alone', () => {
    const groups = groupProjects(projects, linear, ['a'], '');

    assert.deepEqual([ids(groups.yours), ids(groups.team), ids(groups.closed), ids(groups.onlyInLinear)], [['a', 'c'], ['b'], ['d'], ['l1']]);
});

for (const [search, expected] of [['eng-15', ['b']], ['ENG-214', ['b']], ['billing usage', ['b']], ['  Center ', ['c']], ['zebra', []]]) {
    test(`"${search}" finds ${expected.join(', ') || 'nothing'}`, () => {
        const groups = groupProjects(projects, linear, [], search);

        assert.deepEqual([...ids(groups.yours), ...ids(groups.team)], expected);
    });
}

test('a name that an open project has is not free, and one of a closed project is', () => {
    assert.equal(groupProjects(projects, linear, [], 'help CENTER').hasExactName, true);
    assert.equal(groupProjects(projects, linear, [], 'Old checkout').hasExactName, false);
});
