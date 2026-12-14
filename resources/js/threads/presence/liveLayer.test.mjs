import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    applyCursor,
    applyNoteDraft,
    applyWhere,
    cursorsAt,
    draftsAt,
    EMPTY_LIVE_STATE,
    followedSpot,
    forgetPeople,
    isSameSpot,
    joinChipOf,
    peopleAt,
    readCursorPayload,
    readNoteDraftPayload,
    readWherePayload,
    spotOf,
} from './liveLayer.ts';

const v = (id, name) => ({ id, name, firstName: name.split(' ')[0], initials: 'XX', avatarUrl: null, colour: null });
const priya = v(1, 'Priya Nair');
const jonas = v(2, 'Jonas Lund');
const sam = v(3, 'Sam Example');
const elena = v(4, 'Elena Costa');
const ids = (people) => people.map((person) => person.id);
const anchor = { id: 'abc', selector: '[data-yak-id="abc"]', tag: 'button', text: 'Add deal', path: 'body > div:nth-of-type(1) > button:nth-of-type(1)' };
const board = { target: 'file:board', path: null };
const where = (target, path = null, scrollY = null) => ({ target, path, scrollY });
const cursor = (extra = {}) => ({ target: 'file:board', path: null, anchor, x: 0.5, y: 0.25, mode: 'point', ...extra });

test('reads a where payload and drops one with an unknown target, a long path or a scroll outside 0 to 1', () => {
    assert.deepEqual(readWherePayload(where('file:board', 'before', 0.5)), where('file:board', 'before', 0.5));
    assert.deepEqual(readWherePayload(where(null)), where(null));
    assert.deepEqual(readWherePayload(where('app', '/deals')), where('app', '/deals'));
    assert.deepEqual(readWherePayload(where('thread:abc_1')), where('thread:abc_1'));
    assert.deepEqual(readWherePayload(where('code:src/Deal Card.tsx')), where('code:src/Deal Card.tsx'));
    assert.equal(readWherePayload(where('elsewhere')), null);
    assert.equal(readWherePayload(where('file:bad id')), null);
    assert.equal(readWherePayload(where('code:a\nb')), null);
    assert.equal(readWherePayload(where('code:' + 'a'.repeat(1025))), null);
    assert.equal(readWherePayload(where('app', 'a'.repeat(1025))), null);
    assert.equal(readWherePayload(where('app', 7)), null);
    assert.equal(readWherePayload(where('app', null, 1.1)), null);
    assert.equal(readWherePayload(where('app', null, -0.1)), null);
    assert.equal(readWherePayload(where('app', null, Number.NaN)), null);
    assert.equal(readWherePayload('where'), null);
    assert.equal(readWherePayload(null), null);
});

test('reads a cursor payload and drops one whose anchor breaks a frame cap or whose x or y is outside 0 to 1', () => {
    assert.deepEqual(readCursorPayload(cursor()), cursor());
    assert.deepEqual(readCursorPayload(cursor({ mode: 'note' })), cursor({ mode: 'note' }));
    assert.equal(readCursorPayload(cursor({ anchor: { ...anchor, selector: 'a'.repeat(1025) } })), null);
    assert.equal(readCursorPayload(cursor({ anchor: { ...anchor, text: 'a'.repeat(201) } })), null);
    assert.equal(readCursorPayload(cursor({ x: 1.01 })), null);
    assert.equal(readCursorPayload(cursor({ y: -0.01 })), null);
    assert.equal(readCursorPayload(cursor({ mode: 'draw' })), null);
    assert.equal(readCursorPayload(cursor({ target: null })), null);
    assert.deepEqual(readCursorPayload(cursor({ anchor: null, x: 0, y: 0 }))?.anchor, null);
});

test('reads a note draft for an element and for lines and drops a text over 1000 characters', () => {
    const element = { target: 'file:board', path: null, anchor: { kind: 'element', element: anchor }, text: 'Make this bigger' };
    const lines = { target: 'code:src/a.ts', path: null, anchor: { kind: 'lines', repo: 'acme/widgets', path: 'src/a.ts', side: 'new', startLine: 3, endLine: 5 }, text: 'Rename' };

    assert.deepEqual(readNoteDraftPayload(element), element);
    assert.deepEqual(readNoteDraftPayload(lines), lines);
    assert.deepEqual(readNoteDraftPayload({ ...element, text: null }), { ...element, text: null });
    assert.equal(readNoteDraftPayload({ ...element, text: 'a'.repeat(1000) })?.text.length, 1000);
    assert.equal(readNoteDraftPayload({ ...element, text: '𝔘'.repeat(1001) }), null);
    assert.equal(readNoteDraftPayload({ ...element, text: 'a'.repeat(1001) }), null);
    assert.equal(readNoteDraftPayload({ ...lines, anchor: { ...lines.anchor, side: 'middle' } }), null);
    assert.equal(readNoteDraftPayload({ ...lines, anchor: { ...lines.anchor, startLine: 1.5 } }), null);
    assert.equal(readNoteDraftPayload({ ...element, anchor: { kind: 'element', element: { ...anchor, tag: 'Bad Tag' } } }), null);
    assert.equal(readNoteDraftPayload({ ...element, anchor: { kind: 'other' } }), null);
});

test('never reads identity from a payload', () => {
    const extra = { userId: 9, name: 'Mallory', id: 9 };

    for (const result of [readWherePayload({ ...where('app'), ...extra }), readCursorPayload({ ...cursor(), ...extra }), readNoteDraftPayload({ target: 'app', path: null, anchor: { kind: 'element', element: anchor }, text: 'x', ...extra })]) {
        assert.ok(result !== null);
        assert.equal('userId' in result, false);
        assert.equal('name' in result, false);
        assert.equal('id' in result, false);
    }
});

test('keeps only the latest cursor per person and removes it on a null anchor', () => {
    let state = applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 100);
    state = applyCursor(state, 2, cursor({ x: 0.1 }), 200);
    state = applyCursor(state, 2, cursor({ x: 0.9 }), 300);

    assert.deepEqual(cursorsAt(state, [priya, jonas], 1, board, 400).map((entry) => entry.x), [0.9]);

    state = applyCursor(state, 2, cursor({ anchor: null, x: 0, y: 0 }), 500);

    assert.deepEqual(cursorsAt(state, [priya, jonas], 1, board, 600), []);
});

test("shows a cursor only while its sender's where is the same spot", () => {
    let state = applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 100);
    state = applyCursor(state, 2, cursor(), 200);
    state = applyNoteDraft(state, 2, { target: 'file:board', path: null, anchor: { kind: 'element', element: anchor }, text: 'Hi' }, 200);

    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 300).length, 1);
    assert.equal(draftsAt(state, [priya, jonas], 1, board).length, 1);

    state = applyWhere(state, 2, where('file:other'), 400);

    assert.deepEqual(cursorsAt(state, [priya, jonas], 1, board, 500), []);
    assert.deepEqual(draftsAt(state, [priya, jonas], 1, board), []);
    assert.deepEqual(peopleAt(state, [priya, jonas], 1, board), []);

    state = applyWhere(state, 2, where('file:board', 'before'), 600);

    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 700).length, 0);
    assert.equal(isSameSpot({ target: 'a', path: null }, { target: 'a', path: 'before' }), false);
    assert.equal(isSameSpot(null, null), false);
});

test('marks a cursor idle after 3 s and drops it after 60 s', () => {
    let state = applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 0);
    state = applyCursor(state, 2, cursor(), 1000);

    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 4000)[0].isIdle, false);
    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 4001)[0].isIdle, true);
    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 61000).length, 1);
    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 61001).length, 0);
});

test('does not count myself, another tab of mine, or a person who left', () => {
    let state = applyWhere(EMPTY_LIVE_STATE, 1, where('file:board'), 0);
    state = applyWhere(state, 2, where('file:board'), 0);
    state = applyCursor(state, 1, cursor(), 10);
    state = applyCursor(state, 2, cursor(), 10);

    assert.deepEqual(ids(peopleAt(state, [priya, priya, jonas], 1, board)), [2]);
    assert.deepEqual(ids(cursorsAt(state, [priya, priya, jonas], 1, board, 20).map((entry) => entry.person)), [2]);
    assert.deepEqual(peopleAt(state, [priya], 1, board), []);
    assert.deepEqual(cursorsAt(state, [priya], 1, board, 20), []);
    assert.equal(joinChipOf(state, [priya, priya], 1, null), null);
    assert.deepEqual(Object.keys(forgetPeople(state, [1]).where), ['1']);
    assert.deepEqual(Object.keys(forgetPeople(state, [1]).cursors), ['1']);
});

test('picks the chip target with most people and never my own target', () => {
    let state = applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 100);
    state = applyWhere(state, 3, where('file:board', 'before'), 110);
    state = applyWhere(state, 4, where('app'), 50);
    const members = [priya, jonas, sam, elena];

    assert.deepEqual(joinChipOf(state, members, 1, null), { target: 'file:board', people: [jonas, sam] });
    assert.equal(joinChipOf(state, members, 1, { target: 'file:board', path: null }).target, 'app');
    assert.equal(joinChipOf(applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 1), [priya, jonas], 1, board), null);

    const tied = applyWhere(applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 200), 4, where('app'), 100);

    assert.equal(joinChipOf(tied, members, 1, null).target, 'app');
});

test('says gone for a followed person who left or has no output open', () => {
    let state = applyWhere(EMPTY_LIVE_STATE, 2, where('file:board', null, 0.4), 100);

    assert.deepEqual(followedSpot(state, [priya, jonas], 2), { spot: board, scrollY: 0.4 });
    assert.equal(followedSpot(state, [priya], 2), 'gone');
    assert.equal(followedSpot(EMPTY_LIVE_STATE, [priya, jonas], 2), null);
    assert.equal(followedSpot(applyWhere(state, 2, where(null), 200), [priya, jonas], 2), 'gone');
    assert.equal(spotOf(state, 2).target, 'file:board');
});

test('keeps the largest payload under 9000 bytes of JSON', () => {
    const element = { id: 'a'.repeat(64), selector: 's'.repeat(1024), tag: 'x'.repeat(32).replace(/^x/, 'a'), text: 't'.repeat(200), path: 'p'.repeat(1024) };
    const draft = {
        target: 'code:' + 'c'.repeat(1019),
        path: 'q'.repeat(1024),
        anchor: { kind: 'element', element },
        text: '𝔘'.repeat(1000),
    };
    const lines = { ...draft, anchor: { kind: 'lines', repo: 'r'.repeat(1024), path: 'f'.repeat(1024), side: 'old', startLine: 99999, endLine: 99999 } };

    for (const payload of [draft, lines, cursor({ target: draft.target, path: draft.path, anchor: element })]) {
        assert.ok(Buffer.byteLength(JSON.stringify(payload)) < 9000);
    }
    assert.ok(readNoteDraftPayload(draft) !== null);
    assert.ok(readNoteDraftPayload(lines) !== null);
});

test('reads no path that carries a control character', () => {
    assert.equal(readWherePayload(where('app', '/\t/other.test/login')), null);
    assert.equal(readWherePayload(where('app', '/a\nb')), null);
    assert.equal(readCursorPayload(cursor({ path: '/a\u0000b' })), null);
    assert.deepEqual(readWherePayload(where('app', '/deals?x=1 2')), where('app', '/deals?x=1 2'));
});

test("drops a sender's cursor and draft when their where moves to another spot and keeps them on a scroll", () => {
    const draft = { target: 'file:board', path: null, anchor: { kind: 'element', element: anchor }, text: 'Ghost draft text' };
    let state = applyWhere(EMPTY_LIVE_STATE, 2, where('file:board'), 100);
    state = applyCursor(state, 2, cursor(), 200);
    state = applyNoteDraft(state, 2, draft, 200);
    state = applyWhere(state, 2, where('file:board', null, 0.4), 300);

    assert.equal(cursorsAt(state, [priya, jonas], 1, board, 400).length, 1);
    assert.equal(draftsAt(state, [priya, jonas], 1, board).length, 1);

    state = applyWhere(state, 2, where('app'), 500);
    state = applyWhere(state, 2, where('file:board'), 600);

    assert.equal(state.cursors[2], undefined);
    assert.equal(state.drafts[2], undefined);
    assert.deepEqual(cursorsAt(state, [priya, jonas], 1, board, 700), []);
    assert.deepEqual(draftsAt(state, [priya, jonas], 1, board), []);
});

test('keeps people and pointers on different apps of one preview apart, and reads no app as the default app', () => {
    const web = { target: 'app', path: '/deals' };
    const api = { target: 'app', path: '/deals', app: 'api' };
    let state = applyWhere(EMPTY_LIVE_STATE, 2, readWherePayload({ target: 'app', path: '/deals', app: 'api', scrollY: null }), 100);
    state = applyCursor(state, 2, readCursorPayload({ target: 'app', path: '/deals', app: 'api', anchor, x: 0.5, y: 0.5, mode: 'point' }), 100);

    assert.deepEqual(spotOf(state, 2), api);
    assert.deepEqual(ids(peopleAt(state, [priya, jonas], 1, api)), [2]);
    assert.deepEqual(peopleAt(state, [priya, jonas], 1, web), []);
    assert.equal(cursorsAt(state, [priya, jonas], 1, api, 200).length, 1);
    assert.equal(cursorsAt(state, [priya, jonas], 1, web, 200).length, 0);
    assert.equal(isSameSpot(web, { target: 'app', path: '/deals', app: null }), true);
    assert.equal(isSameSpot(web, api), false);
    assert.deepEqual(readWherePayload(where('app', '/deals')), where('app', '/deals'));
    assert.equal(readWherePayload({ target: 'app', path: '/deals', app: 'Not An App', scrollY: null }), null);
});

test('hands the follower the app of the person they follow', () => {
    const state = applyWhere(EMPTY_LIVE_STATE, 2, readWherePayload({ target: 'app', path: '/v1/deals', app: 'api', scrollY: 0.2 }), 100);

    assert.deepEqual(followedSpot(state, [priya, jonas], 2), { spot: { target: 'app', path: '/v1/deals', app: 'api' }, scrollY: 0.2 });
});
