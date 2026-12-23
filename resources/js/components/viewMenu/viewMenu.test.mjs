import assert from 'node:assert/strict';
import { test } from 'node:test';
import { withHeadings } from './groupedRows.ts';
import { filterField, groupSubmenu, submenuAt } from './menuSpec.ts';

const rows = [
    { repo: 'app', state: 'Done' },
    { repo: 'app', state: 'Working' },
    { repo: 'docs', state: 'Working' },
];
const levels = [{ titleOf: (row) => row.repo, isMono: true }, { titleOf: (row) => row.state }];
const outline = (entries) => entries.map((entry) => (entry.kind === 'heading' ? `${'#'.repeat(entry.level + 1)} ${entry.title}${entry.count === null ? '' : ` ${entry.count}`}` : entry.row.state));

test('a heading stands where a group starts, and a new first level starts the second level again', () => {
    assert.deepEqual(outline(withHeadings(rows, levels)), ['# app', '## Done', 'Done', '## Working', 'Working', '# docs', '## Working', 'Working']);
    assert.deepEqual(outline(withHeadings(rows, levels.slice(0, 1), { isWhole: true })), ['# app 2', 'Done', 'Working', '# docs 1', 'Working']);
    assert.deepEqual(outline(withHeadings(rows, [])), ['Done', 'Working', 'Working']);
});

test('the second level is offered once there is a first, without the first, and leaves with it', () => {
    const sent = [];
    const options = [{ key: 'repo', label: 'Repository' }, { key: 'state', label: 'State' }];
    const menu = (group, subgroup) => groupSubmenu({ options, group, subgroup, onChange: (next) => sent.push(next) });

    assert.equal(menu(null, null).sections.length, 1);
    assert.deepEqual(menu('repo', 'state').sections[1].entries.map((entry) => entry.key), ['state', 'none']);
    assert.equal(menu('repo', 'state').value, 'Repository, state');
    menu('repo', 'state').sections[0].entries.find((entry) => entry.key === 'state').onSelect();
    menu('repo', 'state').sections[0].entries.find((entry) => entry.key === 'none').onSelect();
    assert.deepEqual(sent, [{ group: 'state', subgroup: null }, { group: null, subgroup: null }]);
});

test('a picked value that the list no longer offers stays in the menu, so it can be taken off', () => {
    const sent = [];
    const field = filterField({ key: 'repo', label: 'Repository', options: [{ key: 'acme/app', label: 'acme/app' }], picked: ['acme/gone'], onChange: (next) => sent.push(next) });

    assert.equal(field.value, 'acme/gone');
    field.sections[0].entries.find((entry) => entry.key === 'acme/gone').onSelect();
    assert.deepEqual(sent, [[]]);
});

test('a path to a submenu that is gone leads nowhere', () => {
    const inner = { kind: 'submenu', key: 'repo', label: 'Repository', sections: [] };
    const sections = [{ key: 'a', entries: [{ kind: 'submenu', key: 'filter', label: 'Filter', sections: [{ key: 'b', entries: [inner] }] }] }];

    assert.equal(submenuAt(sections, ['filter', 'repo']), inner);
    assert.equal(submenuAt(sections, ['filter', 'gone']), null);
    assert.equal(submenuAt(sections, []), null);
});
