import assert from 'node:assert/strict';
import { test } from 'node:test';
import { appPlaceKey, groupByPlace, pinnedTo, placeOf } from './notePlaces.ts';

const app = (number, path, extra = {}) => ({ id: number, number, surface: 'app', anchor: { app: null, path, tag: 'button', text: 'Save' }, ...extra });
const code = (number, path, startLine = 3, endLine = 3, side = 'new') => ({ id: number, number, surface: 'code', anchor: { repo: 'acme/widgets', path, side, startLine, endLine } });

test('names each kind of place', () => {
    assert.deepEqual(placeOf(code(1, 'app/Models/Deal.php')), { key: 'code:acme/widgets:app/Models/Deal.php', heading: 'Deal.php', phrase: 'Deal.php', label: 'Deal.php', hereLabel: 'This file' });
    assert.deepEqual([placeOf(app(1, '/billing')).heading, placeOf(app(1, '/billing')).phrase], ['Page /billing', 'page /billing']);
    assert.equal(placeOf(app(1, '/billing', { anchor: { app: 'admin', path: '/billing' } })).heading, 'Admin page /billing');
    assert.equal(placeOf({ surface: 'shared_file', anchor: { artifactId: 'a1', fileName: 'plan.html' } }).key, 'file:a1');
    assert.equal(placeOf({ surface: 'api_response', anchor: { responseId: 'r1', method: 'GET', path: '/v1/deals' } }).label, 'GET /v1/deals');
});

test('groups notes by place, the place on screen first, then by first note', () => {
    const notes = [app(3, '/billing'), app(1, '/dashboard'), app(2, '/billing'), code(4, 'a.ts')];
    const groups = groupByPlace(notes, appPlaceKey(null, '/billing'));

    assert.deepEqual(groups.map((group) => [group.place.heading, group.isHere, group.notes.map((note) => note.number)]), [
        ['Page /billing', true, [2, 3]],
        ['Page /dashboard', false, [1]],
        ['a.ts', false, [4]],
    ]);
});

test('keeps note order when nothing is on screen', () => {
    assert.deepEqual(groupByPlace([app(2, '/b'), app(1, '/a')], null).map((group) => group.place.label), ['/a', '/b']);
});

test('says what a note points at', () => {
    assert.equal(pinnedTo(code(1, 'a.ts', 22, 24)), 'Lines 22 to 24');
    assert.equal(pinnedTo(code(1, 'a.ts', 5, 5, 'old')), 'Removed line 5');
    assert.equal(pinnedTo(app(1, '/')), '“Save”');
    assert.equal(pinnedTo(app(1, '/', { anchor: { app: null, path: '/', tag: 'img', text: ' ' } })), 'img element');
    assert.equal(pinnedTo({ surface: 'api_response', anchor: { requestName: 'List deals', status: 200 } }), 'List deals · 200');
});

test('tells the same file of two repositories apart', () => {
    const readme = (number, repo) => ({ id: number, number, surface: 'code', anchor: { repo, path: 'README.md', side: 'new', startLine: 1, endLine: 1 } });

    assert.equal(groupByPlace([readme(1, 'acme/widgets'), readme(2, 'acme/api')], 'code:acme/widgets:README.md').length, 2);
});
