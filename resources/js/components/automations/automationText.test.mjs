import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mayLines, runsOnDefaults, whoChange, worksIn, stripSlots, stripSummary, isDraftIncomplete } from './automationText.ts';

const mark = (id, state) => ({ id, state, headline: null, at: '2026-12-12T10:00:00Z', threadId: null });
const row = (extra = {}) => ({ name: 'A', prompt: 'p', trigger: 'time', check: null, repository: null, tell: [], allowedWrites: [], ...extra });
const analytics = { id: 1, name: 'Analytics', slug: 'analytics', tools: [{ name: 'read_report', description: '', isRead: true }, { name: 'archive', description: '', isRead: false }] };

test('the strip always has 24 slots, oldest first, padded on the left', () => {
    const slots = stripSlots([mark(3, 'result'), mark(2, 'quiet'), mark(1, 'quiet')]);

    assert.equal(slots.length, 24);
    assert.deepEqual(slots.slice(0, 21), Array(21).fill(null));
    assert.deepEqual(slots.slice(21).map((slot) => slot.id), [1, 2, 3]);
});

test('the strip is described in words for a screen reader', () => {
    assert.equal(stripSummary([]), 'No runs yet');
    assert.equal(stripSummary([mark(2, 'result'), mark(1, 'quiet')]), 'Last 2 runs: 1 found something, 1 nothing to report');
});

test('a write tool asks first until the card allowed it by name', () => {
    assert.deepEqual(mayLines(row(), [analytics]).asksFirst, ['Change things in Analytics']);
    assert.deepEqual(mayLines(row({ allowedWrites: ['analytics.archive'] }), [analytics]).asksFirst, []);
    assert.ok(mayLines(row({ allowedWrites: ['analytics.archive'] }), [analytics]).allowed.includes('Archive in Analytics'));
});

test('a draft that Yak could not read is incomplete', () => {
    assert.equal(isDraftIncomplete(row({ name: '' })), true);
    assert.equal(isDraftIncomplete(row({ trigger: 'check' })), true);
    assert.equal(isDraftIncomplete(row()), false);
});

test('a built-in job says in how many repositories it works', () => {
    const repositories = (...excluded) => excluded.map((isExcluded) => ({ isExcluded }));

    assert.deepEqual(worksIn([]), { label: 'No repositories yet', tag: null });
    assert.deepEqual(worksIn(repositories(false)), { label: 'All', tag: '1 repository' });
    assert.deepEqual(worksIn(repositories(false, true, false)), { label: '2', tag: 'of 3 repositories' });
    assert.deepEqual(worksIn(repositories(true, true)), { label: 'None', tag: 'of 2 repositories' });
});

test('another choice of who it is for says what it does, and the saved one says nothing', () => {
    const shared = { id: 1, name: 'Yak' };
    const saved = (extra) => ({ isDraft: false, isPrivate: true, runsOn: { account: { id: 2, name: 'My Claude account', isSystem: false } }, ...extra });

    assert.equal(whoChange(saved(), true, shared), null);
    assert.equal(whoChange(saved({ isDraft: true }), false, shared), null);
    assert.match(whoChange(saved(), false, shared).text, /it runs on Yak, the shared account, in place of My Claude account\. Threads it already opened stay private\./);
    assert.match(whoChange(saved({ runsOn: { account: { ...shared, isSystem: true } } }), false, shared).text, /^everyone sees it/);
    assert.match(whoChange(saved({ isPrivate: false }), true, shared).text, /your teammates stop seeing it/);
});

test('an automation for the team gets the shared account of its repository and no default of the person', () => {
    const account = (id, isSystem, extra = {}) => ({ id, name: `Account ${id}`, isSystem, isDefault: false, defaultModel: null, defaultEffort: null, ...extra });
    const picker = { accounts: [account(1, true, { isDefault: true }), account(2, false, { isDefault: true, defaultModel: 'opus' }), account(3, true, { defaultModel: 'sonnet' })], defaultsByRepo: { 'acme/app': { accountId: 2, model: 'opus', effort: 'high' } } };
    const defaults = (isPrivate) => runsOnDefaults(picker, { '': 1, 'acme/app': 3 }, { isPrivate, repository: 'acme/app', accountId: '', model: null, effort: null });

    assert.equal(defaults(true).defaultAccount.id, 2);
    assert.equal(defaults(false).defaultAccount.id, 3);
    assert.deepEqual([defaults(false).model, defaults(false).effort], ['sonnet', null]);
});
