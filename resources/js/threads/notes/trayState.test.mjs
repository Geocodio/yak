import assert from 'node:assert/strict';
import { test } from 'node:test';
import { notesCountLabel, trayState, trayWhere } from './trayState.ts';

const note = (number, state, sendKey = null, path = 'resources/js/DealCard.tsx') => ({ id: number, number, state, sendKey, surface: 'code', anchor: { repo: 'acme/widgets', path } });

test('shows nothing without notes', () => {
    assert.equal(trayState([], [], null, null).state, 'none');
});

test('ready notes come first', () => {
    const result = trayState([note(1, 'sent', 'k'), note(2, 'ready')], [], null, null);

    assert.equal(result.state, 'notes');
    assert.equal(result.count, 1);
    assert.deepEqual(result.notes.map((entry) => entry.number), [2]);
});

test('a set in the queue is waiting, a running set is working', () => {
    const notes = [note(1, 'sent', 'k'), note(2, 'sent', 'k')];

    assert.equal(trayState(notes, ['k'], null, null).state, 'waiting');
    assert.equal(trayState(notes, [], 'k', null).state, 'working');
    assert.equal(trayState(notes, [], 'k', null).count, 2);
});

test('the set answered just now is done, and older answered sets show nothing', () => {
    const notes = [note(1, 'done', 'a'), note(2, 'done', 'b'), note(3, 'done', 'b')];
    const result = trayState(notes, [], null, 'b');

    assert.equal(result.state, 'done');
    assert.equal(result.count, 2);
    assert.equal(trayState(notes, [], null, null).state, 'none');
});

test('a set with a note still sent is not done', () => {
    assert.equal(trayState([note(1, 'done', 'a'), note(2, 'sent', 'a')], [], null, null).state, 'working');
});

test('outdated notes alone show nothing', () => {
    assert.equal(trayState([note(1, 'outdated')], [], null, null).state, 'none');
});

test('says where with one note, one place and several places', () => {
    assert.equal(trayWhere([note(1, 'ready')]), 'on DealCard.tsx');
    assert.equal(trayWhere([note(1, 'ready'), note(2, 'ready'), note(3, 'ready', null, 'app/api.php')]), '2 on DealCard.tsx, 1 on api.php');
});

test('names three places and counts the rest', () => {
    const notes = ['a.ts', 'b.ts', 'c.ts', 'd.ts', 'e.ts'].map((path, index) => note(index + 1, 'ready', null, path));

    assert.equal(trayWhere(notes), '1 on a.ts, 1 on b.ts, 1 on c.ts and 2 more');
});

test('labels the count', () => {
    assert.equal(notesCountLabel(1), '1 note');
    assert.equal(notesCountLabel(3), '3 notes');
});

test('names a shared file by its file name', () => {
    const element = (number) => ({ id: number, number, state: 'ready', sendKey: null, surface: 'shared_file', anchor: { fileName: 'review-site.html' } });

    assert.equal(trayWhere([element(1)]), 'on review-site.html');
    assert.equal(trayWhere([element(1), element(2), note(3, 'ready')]), '2 on review-site.html, 1 on DealCard.tsx');
});

test('names a page of the running app as a page with its path, and the place on screen as this page', () => {
    const app = (number, path = '/contacts') => ({ id: number, number, state: 'ready', sendKey: null, surface: 'app', anchor: { app: null, path } });

    assert.equal(trayWhere([app(1)]), 'on page /contacts');
    assert.equal(trayWhere([app(1), app(2), app(3, '/dashboard')]), '2 on page /contacts, 1 on page /dashboard');
    assert.equal(trayWhere([app(1), app(2), app(3, '/dashboard')], 'app::/contacts'), '2 on this page, 1 on page /dashboard');
    assert.equal(trayWhere([app(1), note(2, 'ready')], 'code:acme/widgets:resources/js/DealCard.tsx'), '1 on page /contacts, 1 on this file');
});

test('says places that read the same once, with their notes counted together', () => {
    assert.equal(trayWhere([note(1, 'ready', null, 'a/index.ts'), note(2, 'ready', null, 'b/index.ts'), note(3, 'ready')]), '2 on index.ts, 1 on DealCard.tsx');
});
