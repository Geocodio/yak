import assert from 'node:assert/strict';
import { test } from 'node:test';
import { listRows, rowStatus, whereText } from './listRows.ts';

const VIEWER = { zone: 'UTC', locale: 'en-US' };
const NOW = Date.parse('2027-03-10T10:20:00Z');
const mark = (state, id = 1) => ({ id, state, headline: null, at: '2027-03-10T08:00:00Z', threadId: null });
const row = (over = {}) => ({
    id: 'a1', name: 'Trim CI', trigger: 'time', schedule: { every: 'weekday', at: '06:00' }, timezone: 'UTC', triggerText: null, repositories: ['acme/web'], repositoryMode: 'one', builtIn: null,
    isActive: true, isDraft: false, isPrivate: false, pausedReason: null, nextRunAt: '2027-03-11T06:00:00Z', runs: [], ...over,
});

test('a row is on, failing, running, paused, off or not on yet', () => {
    assert.equal(rowStatus(row()), 'on');
    assert.equal(rowStatus(row({ runs: [mark('failed')] })), 'failing');
    assert.equal(rowStatus(row({ runs: [mark('running')] })), 'running');
    assert.equal(rowStatus(row({ runs: [mark('waiting')] })), 'running');
    assert.equal(rowStatus(row({ isActive: false, pausedReason: 'Nobody looked at its work for 14 days.' })), 'paused');
    assert.equal(rowStatus(row({ isActive: false })), 'off');
    assert.equal(rowStatus(row({ isActive: false, isDraft: true })), 'draft');
});

test('the places an automation works in are named short', () => {
    assert.equal(whereText([], 'one'), null);
    assert.equal(whereText(['acme/web'], 'one'), 'web');
    assert.equal(whereText(['acme/web', 'acme/api'], 'list'), 'web and api');
    assert.equal(whereText(['a/b', 'a/c', 'a/d'], 'list'), '3 repositories');
    assert.equal(whereText([], 'all'), 'every repository');
});

test('rows that need a look come first, then by name, and a built-in job without a page has no id', () => {
    const rows = listRows({
        automations: [row({ id: 'b', name: 'Beta' }), row({ id: 'a', name: 'Alpha', runs: [mark('failed')] }), row({ id: 'c', name: 'Gamma', isActive: false }), { id: 'p', name: 'Theirs', isActive: true, createdBy: 'Sam', isNameOnly: true }],
        builtIns: [{ id: 'flaky-test', name: 'Fix flaky tests', triggerText: 'Every 2 hours', isActive: true, runs: [mark('result')] }],
    }, VIEWER, NOW);

    assert.deepEqual(rows.map((r) => r.name), ['Alpha', 'Beta', 'Fix flaky tests', 'Theirs', 'Gamma']);
    assert.equal(rows[2].id, null);
    assert.equal(rows[2].isBuiltIn, true);
    assert.equal(rows[3].isNameOnly, true);
    assert.equal(rows[0].last.label, 'Failed');
    assert.equal(rows[1].next, 'Tomorrow 6:00 AM');
});

test('a yak does the work, and sleeps while the automation is paused or off', () => {
    const rows = listRows({ automations: [row({ id: 'a', name: 'A CI job' }), row({ id: 'b', name: 'B CI job', isActive: false, pausedReason: 'Nobody looked.' }), row({ id: 'c', name: 'C CI job', isActive: false }), row({ id: 'd', name: 'D CI job', isActive: false, isDraft: true })], builtIns: [] }, VIEWER, NOW);

    assert.deepEqual(rows.map((one) => [one.status, one.yak]), [['on', 'health'], ['paused', 'sleep'], ['off', 'sleep'], ['draft', 'health']]);
});

test('what starts a row shows in place of a time when it has none', () => {
    const rows = listRows({ automations: [row({ id: 'x', name: 'A', trigger: 'call', nextRunAt: null }), row({ id: 'y', name: 'B', trigger: 'event', nextRunAt: null, triggerText: 'When a release was published' }), row({ id: 'z', name: 'C', isActive: false })], builtIns: [] }, VIEWER, NOW);

    assert.equal(rows[0].next, 'When called');
    assert.equal(rows[1].next, 'When it happens');
    assert.equal(rows[1].when, 'When a release was published');
    assert.equal(rows[2].next, null);
});

test('a built-in job without an automation of its own says what starts it while it is on', () => {
    const legacy = (over) => ({ id: 'j', name: 'J', description: '', trigger: 'event', triggerText: 'When a pull request was merged', may: [], isActive: true, setUpUrl: null, repositories: [], runs: [], ...over });
    const rows = listRows({ automations: [], builtIns: [legacy({}), legacy({ id: 'k', name: 'K', trigger: 'time' }), legacy({ id: 'l', name: 'L', isActive: false })] }, VIEWER, NOW);

    assert.deepEqual(rows.map((one) => one.next), ['When it happens', null, null]);
});
