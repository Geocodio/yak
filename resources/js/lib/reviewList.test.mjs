import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DEFAULT_ARRANGEMENT, arrange } from './reviewList.ts';

const row = (id, facts = {}) => ({ id, repo: 'api', issues: [], isDraft: false, author: { login: 'noor', name: 'Noor', isYou: false }, yakReview: 'ok', openedAt: `2026-01-0${id}`, updatedAt: `2026-02-0${id}`, isAsked: false, isMine: false, isNobodys: false, isOthers: false, isReviewed: false, step: 'nobody', ...facts });
const rows = [
    row(1, { isAsked: true, step: 'asked' }),
    row(2, { isMine: true, step: 'ready', repo: 'web', author: { login: 'me', name: 'Me', isYou: true } }),
    row(3, { isMine: true, step: 'new-commits' }),
    row(4, { isNobodys: true, isDraft: true, issues: ['ENG-1'] }),
];
const ids = (sections) => sections.flatMap((section) => section.blocks.flatMap((block) => block.rows.map(({ id }) => id)));

test('"For me" has what is asked and then your own, by next step', () => {
    const sections = arrange(rows, DEFAULT_ARRANGEMENT);

    assert.deepEqual(sections.map(({ title }) => title), ['Asked for your review', 'Self-review']);
    assert.deepEqual(sections[1].blocks.map(({ title }) => title), ['New commits since your self-review', 'Ready to merge']);
    assert.deepEqual(ids(sections), [1, 3, 2]);
});

test('a view, a filter, a group and an order', () => {
    assert.deepEqual(ids(arrange(rows, { ...DEFAULT_ARRANGEMENT, view: 'nobody' })), [4]);
    assert.deepEqual(ids(arrange(rows, { ...DEFAULT_ARRANGEMENT, view: 'all', filters: { state: ['open'], repo: ['api'] }, group: 'none', order: 'newest' })), [3, 1]);
    assert.deepEqual(arrange(rows, { ...DEFAULT_ARRANGEMENT, view: 'all', group: 'issue' })[0].blocks.map(({ title }) => title), ['ENG-1', 'No issue']);
    assert.deepEqual(arrange(rows, { ...DEFAULT_ARRANGEMENT, filters: { yak: ['none'] } }), []);
});
