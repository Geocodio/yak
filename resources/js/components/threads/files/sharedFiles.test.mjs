import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardPeople, openAction, placeSharedFiles } from './sharedFiles.ts';

const event = (sequence) => ({ type: 'event', item: { sequence } });
const person = () => ({ type: 'person' });
const file = (id, anchorSequence) => ({ id, anchorSequence });

test('a turn\'s files sit after the last event up to their anchor', () => {
    const entries = [event(1), event(2), person(), event(5), event(6)];
    const { after, trailing } = placeSharedFiles(entries, [file('a', 2), file('b', 2), file('c', 6)]);

    assert.deepEqual(after.get(1).map((group) => group.map((f) => f.id)), [['a', 'b']]);
    assert.deepEqual(after.get(4).map((group) => group.map((f) => f.id)), [['c']]);
    assert.deepEqual(trailing, []);
});

test('files without an anchor, or before any loaded event, go at the end', () => {
    const { after, trailing } = placeSharedFiles([event(10)], [file('a', null), file('b', 3)]);

    assert.equal(after.size, 0);
    assert.deepEqual(trailing.map((f) => f.id), ['a', 'b']);
});

import { newestUpdates, placeFileUpdates } from './sharedFiles.ts';

test('a later version sits after the event it changed after, and an unanchored one goes last', () => {
    const entries = [event(1), event(5), event(9)];
    const report = { id: 'a', versions: [{ version: 2, anchorSequence: 6, createdAt: '2026-11-20T10:00:00Z' }, { version: 3, anchorSequence: null, createdAt: '2026-11-20T11:00:00Z' }] };
    const { after, trailing } = placeFileUpdates(entries, [report]);

    assert.deepEqual(after.get(1).map((update) => update.version.version), [2]);
    assert.deepEqual(trailing.map((update) => update.version.version), [3]);
    assert.equal(placeFileUpdates(entries, [{ id: 'b', versions: [] }]).after.size, 0);
});

test('a file saved twice at one point is listed once, with its newest version', () => {
    const update = (id, version) => ({ file: { id }, version: { version } });

    assert.deepEqual(newestUpdates([update('a', 2), update('b', 5), update('a', 3)]), [update('a', 3), update('b', 5)]);
});

import { linkSharedImages } from './sharedFiles.ts';

const urls = new Map([['shot one.png', { kind: 'image', url: '/files/01A' }], ['b.png', { kind: 'image', url: '/files/01B' }], ['a&b.html', { kind: 'report', url: '/files/01C' }]]);

test('a relative image source naming a shared file gets the file\'s url', () => {
    assert.equal(linkSharedImages('<p><img src="shot%20one.png" alt="One"></p>', urls), '<p><img src="/files/01A" alt="One"></p>');
    assert.equal(linkSharedImages('<img src=".yak-artifacts/shared/b.png" alt="">', urls), '<img src="/files/01B" alt="">');
});

test('an image source naming a shared file that is not an image becomes a link to the file', () => {
    const link = (label) => `<p><a href="/files/01C" target="_blank" rel="noopener noreferrer">${label}</a></p>`;

    assert.equal(linkSharedImages('<p><img src="a%26b.html" alt="Memory page" /></p>', urls), link('Memory page'));
    assert.equal(linkSharedImages('<p><img alt="1 < 2 &amp; 3" src="a%26b.html"></p>', urls), link('1 &lt; 2 &amp; 3'));
    assert.equal(linkSharedImages('<p><img src="a%26b.html" alt=""></p>', urls), link('a&amp;b.html'));
});

test('absolute sources and unknown names stay as written', () => {
    const html = '<img src="https://example.com/b.png"><img src="/b.png"><img src="other.png"><a href="b.png">b</a>';

    assert.equal(linkSharedImages(html, urls), html);
});

const jonas = { id: 1, name: 'Jonas Lund' };
const priya = { id: 2, name: 'Priya Nair' };

test('a card names the first-version askers of its files once each when no list is given', () => {
    assert.deepEqual(cardPeople([{ firstAskedBy: [jonas] }, { firstAskedBy: [jonas, priya] }]), [jonas, priya]);
});

test('a card uses the given list, even an empty one, instead of the first-version askers', () => {
    assert.deepEqual(cardPeople([{ firstAskedBy: [jonas] }], [priya]), [priya]);
    assert.deepEqual(cardPeople([{ firstAskedBy: [jonas] }], []), []);
});

import { railVersions } from './sharedFiles.ts';

test('the rail lists every version newest first and marks those from before others joined', () => {
    const jonas = { id: 1, name: 'Jonas' };
    const file = {
        createdAt: '2026-12-01T10:00:00Z',
        firstAskedBy: [],
        versions: [
            { version: 2, createdAt: '2026-12-01T11:00:00Z', askedBy: [jonas] },
            { version: 3, createdAt: '2026-12-01T12:00:00Z', askedBy: [jonas] },
        ],
    };

    const rows = railVersions(file, '2026-12-01T10:30:00Z');

    assert.deepEqual(rows.map((row) => [row.version, row.beforeOthersJoined]), [[3, false], [2, false], [1, true]]);
    assert.equal(rows[0].askedBy[0], jonas);
});

test('a version from before the second person is not marked without a shared work start', () => {
    const rows = railVersions({ createdAt: '2026-12-01T10:00:00Z', firstAskedBy: [], versions: [] }, null);

    assert.deepEqual(rows.map((row) => row.beforeOthersJoined), [false]);
});

test('an image, video, PDF or text file is viewed in place; a report opens; the rest downloads', () => {
    assert.deepEqual(['report', 'image', 'video', 'pdf', 'text', 'csv', 'file'].map((kind) => openAction({ kind })), ['open', 'view', 'view', 'view', 'view', 'download', 'download']);
});
