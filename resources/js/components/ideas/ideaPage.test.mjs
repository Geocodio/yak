import assert from 'node:assert/strict';
import { test } from 'node:test';
import { ideaPageOf, isPageUnread, pageKey, pageToOpen } from './ideaPage.ts';

const page = (id, minute, fields = {}) => ({ id, name: `${id}.html`, kind: 'report', createdAt: `2026-03-02T09:${minute}:00Z`, anchorSequence: 5, versions: [], ...fields });
const version = (number, minute, anchorSequence = 9) => ({ version: number, createdAt: `2026-03-02T09:${minute}:00Z`, anchorSequence });

test('the page saved last is the one to show, also when an older file got a new version', () => {
    assert.equal(ideaPageOf([page('a', 10), page('b', 20)]).id, 'b');
    assert.equal(ideaPageOf([page('a', 10, { versions: [version(2, 30)] }), page('b', 20)]).id, 'a');
    assert.equal(ideaPageOf([page('a', 20), page('b', 20), page('c', 20)]).id, 'c');
});

test('only HTML files are pages, and the summary counts while it is alone', () => {
    const summary = page('sum', 40, { name: 'where-are-we.html' });

    assert.equal(ideaPageOf([]), null);
    assert.equal(ideaPageOf([page('notes', 10, { name: 'notes.md' }), page('pic', 11, { name: 'pic.png', kind: 'image' })]), null);
    assert.equal(ideaPageOf([summary]).id, 'sum');
    assert.equal(ideaPageOf([page('a', 10), summary]).id, 'a');
});

test('two pages that wait for a pick stay, and the one that lost does not come back', () => {
    const files = [page('a', 10), page('b', 10), page('newer', 30)];
    const variants = { a: 'a.html', b: 'b.html' };

    assert.equal(ideaPageOf(files, [{ state: 'variants', variants, pick: null }]).id, 'a');
    assert.equal(ideaPageOf(files.slice(0, 2), [{ state: 'settled', variants, pick: 'a' }]).id, 'a');
    assert.equal(ideaPageOf(files, [{ state: 'settled', variants, pick: 'a' }]).id, 'newer');
});

const start = { page: 'file:a', shownPage: null, activeDockId: null, hasLookedElsewhere: false, pickedTarget: null, isHeld: false };

test('a page opens by itself, and a newer one takes its place', () => {
    assert.equal(pageToOpen(start), 'file:a');
    assert.equal(pageToOpen({ ...start, page: null }), null);
    assert.equal(pageToOpen({ ...start, activeDockId: 'preview', shownPage: 'file:a', hasLookedElsewhere: true }), null);
    assert.equal(pageToOpen({ ...start, activeDockId: 'preview', shownPage: 'file:old', hasLookedElsewhere: true }), 'file:a');
});

test('nothing takes over from a person who chose something else', () => {
    const after = { ...start, shownPage: 'file:old', hasLookedElsewhere: true };

    assert.equal(pageToOpen({ ...after, activeDockId: 'files' }), null, 'another panel');
    assert.equal(pageToOpen({ ...after, activeDockId: null }), null, 'Preview closed');
    assert.equal(pageToOpen({ ...after, activeDockId: 'preview', pickedTarget: 'file:other' }), null, 'another file');
    assert.equal(pageToOpen({ ...start, hasLookedElsewhere: true }), null, 'an address that names a message');
    assert.equal(pageToOpen({ ...after, activeDockId: 'preview', isHeld: true }), null, 'writing on the page');
});

test('a page is unread when it was saved after the last look, and each version has its own key', () => {
    const file = page('a', 10, { versions: [version(2, 30, 12)] });

    assert.equal(isPageUnread(file, 11), true);
    assert.equal(isPageUnread(file, 12), false);
    assert.equal(isPageUnread(file, null), true);
    assert.equal(pageKey(file), 'a@2');
    assert.equal(pageKey(page('a', 10)), 'a@1');
});
