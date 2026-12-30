import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canRoute, fallbackChoices, fallbackStatus, routeCount, standInOf, stopBanners, teamRoutesOn, timeLeft, undoOf, visibleRows, windowPassed, withChanges } from './routes.ts';

const cell = (accountId, routeId = null) => ({ accountId, routeId });
const account = (id, change = {}) => ({ id, name: `Account ${id}`, isShared: false, isMine: true, canManage: true, usable: true, stop: null, standIn: null, stoppedReviews: [], ...change });
const SHARED = 1;
const MINE = 2;
const routing = (change = {}) => ({
    accounts: [account(MINE), account(SHARED, { isShared: true, isMine: false })],
    defaults: { reviews: cell(SHARED), observations: cell(SHARED), setup: cell(SHARED), threads: cell(MINE, MINE) },
    repositories: ['acme/app', 'acme/web'].map((slug) => ({ slug, cells: { reviews: cell(SHARED), observations: cell(SHARED), setup: cell(SHARED), threads: cell(MINE) }, costs: { reviews: 0, observations: 0, setup: 0 } })),
    sharedAccountId: SHARED,
    canRouteTeamWork: true,
    ...change,
});
const route = (repo, work, claude_account_id) => ({ repo, work, claude_account_id });

test('a route of one repository leaves the others alone, and its undo restores the grid', () => {
    const before = routing();
    const changes = [route('acme/web', 'reviews', MINE)];
    const after = withChanges(before, changes);

    assert.deepEqual(after.repositories[1].cells.reviews, cell(MINE, MINE));
    assert.deepEqual(after.repositories[0].cells.reviews, cell(SHARED));
    assert.equal(routeCount(after, MINE), 2);
    assert.equal(routeCount(after, SHARED), 3);
    assert.deepEqual(withChanges(after, undoOf(before, changes)), before);
});

test('a change of all repositories reaches the ones without a route of their own', () => {
    const own = withChanges(routing(), [route('acme/web', 'reviews', SHARED)]);
    const after = withChanges(own, [route('*', 'reviews', MINE)]);

    assert.deepEqual(after.repositories[0].cells.reviews, cell(MINE));
    assert.deepEqual(after.repositories[1].cells.reviews, cell(SHARED, SHARED));
    assert.deepEqual(withChanges(after, [route('*', 'reviews', null)]).repositories[0].cells.reviews, cell(SHARED));
});

test('only an admin routes team work, and nobody uses an account of another person', () => {
    const member = routing({ canRouteTeamWork: false });

    assert.equal(canRoute(routing(), 'acme/app', 'reviews', account(MINE)), true);
    assert.equal(canRoute(member, 'acme/app', 'reviews', account(MINE)), false);
    assert.equal(canRoute(member, 'acme/app', 'threads', account(MINE)), true);
    assert.equal(canRoute(routing(), 'acme/app', 'threads', account(3, { isMine: false })), false);
    assert.equal(canRoute(routing(), '*', 'threads', account(4, { isMine: false, isShared: true })), false);
});

test('a stopped account gets a banner while team work runs on it, and offers the reviews once they can run', () => {
    const limited = account(MINE, { stop: { reason: 'limit', window: 'seven_day', resetsAt: '2026-01-02T00:00:00Z' }, stoppedReviews: [{ repo: 'acme/web', number: 4 }] });
    const onMine = withChanges(routing({ accounts: [limited] }), [route('acme/web', 'reviews', MINE)]);

    assert.deepEqual(teamRoutesOn(onMine, MINE), [{ repo: 'acme/web', work: 'reviews' }]);
    assert.deepEqual(stopBanners(onMine).map(({ kind, repos, canRunReviews }) => ({ kind, repos, canRunReviews })), [{ kind: 'limit', repos: ['acme/web'], canRunReviews: false }]);

    const moved = withChanges(onMine, [route('acme/web', 'reviews', SHARED)]);
    assert.deepEqual(stopBanners(moved).map(({ kind, canRunReviews }) => ({ kind, canRunReviews })), [{ kind: 'reviews', canRunReviews: true }]);
});

test('a limit on an account that runs only threads gets no banner', () => {
    const limited = account(MINE, { stop: { reason: 'limit', window: 'five_hour', resetsAt: '2026-01-02T00:00:00Z' } });

    assert.deepEqual(stopBanners(routing({ accounts: [limited] })), []);
});

test('the list starts with the busiest repositories and keeps every one with its own route', () => {
    const many = routing({ repositories: Array.from({ length: 12 }, (_, index) => ({ ...routing().repositories[0], slug: `acme/repo-${index}` })) });
    const withRoute = withChanges(many, [route('acme/repo-11', 'setup', MINE)]);

    assert.equal(visibleRows(many, '', false).length, 9);
    assert.deepEqual(visibleRows(withRoute, '', false).at(-1).slug, 'acme/repo-11');
    assert.equal(visibleRows(many, '', true).length, 13);
    assert.deepEqual(visibleRows(many, 'REPO-11', false).map((row) => row.slug), ['*', 'acme/repo-11']);
});

test('a route to the account of another admin has no undo, because it cannot be set back', () => {
    const theirs = account(3, { isMine: false, canManage: false });
    const before = routing({ accounts: [account(MINE), theirs] });
    before.repositories[1].cells.reviews = cell(3, 3);

    assert.equal(undoOf(before, [route('acme/web', 'reviews', MINE)]), null);
});

test('a person who covers the shared account runs its reviews and setup, and a shared stand-in all team work', () => {
    const covered = account(SHARED, { isShared: true, isMine: false, standIn: { accountId: 3, until: '2026-01-02T00:00:00Z' } });
    const coverBy = (isShared) => ({ accounts: [covered, account(3, { isMine: false, isShared })] });

    assert.deepEqual(['reviews', 'observations', 'setup', 'threads'].map((work) => standInOf(coverBy(false), work, covered)?.id), [3, undefined, 3, undefined]);
    assert.deepEqual(['reviews', 'observations', 'setup', 'threads'].map((work) => standInOf(coverBy(true), work, covered)?.id), [3, 3, 3, undefined]);
});

const BACKUP = 3;
const week = (percent) => ({ percent, resetsAt: '2026-01-02T00:00:00Z' });
const limit = (resetsAt = '2026-01-02T00:00:00Z') => ({ reason: 'limit', window: 'seven_day', resetsAt });
const sharedAccount = (id, change = {}) => account(id, { isShared: true, isMine: false, weekly: null, waitingThreads: 0, ...change });
const withFallback = (main = {}, backup = {}) => routing({ accounts: [sharedAccount(SHARED, main), sharedAccount(BACKUP, backup)], fallbackAccountId: BACKUP });
const covered = { stop: limit(), standIn: { accountId: BACKUP, until: '2026-01-02T00:00:00Z' } };

test('the banner of a limited account says what the fallback does for it', () => {
    const kindOf = (main, backup) => stopBanners(withFallback(main, backup)).map((banner) => banner.kind);

    assert.deepEqual(kindOf(covered), ['fallback']);
    assert.deepEqual(kindOf(covered, { stop: limit() }), ['bothLimited']);
    assert.deepEqual(kindOf({ stop: limit() }, { usable: false, stop: { reason: 'secret', window: null, resetsAt: null } }), ['fallbackBroken']);
    // A person ended the cover: the plain limit banner, which offers it again.
    assert.deepEqual(kindOf({ stop: limit() }), ['limit']);
    assert.deepEqual(kindOf({ stop: limit(), standIn: { accountId: MINE, until: '2026-01-02T00:00:00Z' } }, { stop: limit() }), ['standIn']);
});

test('the fallback card says whether the fallback stands by, covers or cannot help', () => {
    const statusOf = (value) => fallbackStatus(value).status;
    const elsewhere = withChanges(withFallback(), [route('acme/web', 'reviews', BACKUP)]);

    assert.equal(statusOf(routing({ fallbackAccountId: null })), 'off');
    assert.equal(statusOf(withFallback()), 'standingBy');
    assert.equal(statusOf(withFallback(covered)), 'covering');
    assert.equal(statusOf(withFallback({}, { stop: limit() })), 'limited');
    assert.equal(statusOf(withFallback({}, { usable: false })), 'broken');
    assert.equal(statusOf({ ...withFallback(), fallbackAccountId: SHARED }), 'idle');
    assert.equal(statusOf(elsewhere), 'standingBy');
});

test('the picker marks the account with most of its week left, among those that could take work over', () => {
    const value = { ...withFallback({ weekly: week(10) }, { weekly: week(60) }) };
    value.accounts.push(sharedAccount(4, { weekly: week(30) }));

    assert.deepEqual(fallbackChoices(value).map(({ account: { id }, runsAll, hasMostRoom }) => [id, runsAll, hasMostRoom]), [[SHARED, true, false], [BACKUP, false, false], [4, false, true]]);
});

test('a person picks from their own accounts and the shared ones, and never from those of others', () => {
    const value = withFallback();
    value.accounts.push(account(4), account(5, { isMine: false }));

    assert.deepEqual(fallbackChoices(value).map((choice) => choice.account.id), [4, SHARED, BACKUP]);
});

test('observations move to a person\'s own account only when it is the fallback', () => {
    const main = sharedAccount(SHARED, { standIn: { accountId: MINE, until: '2026-01-02T00:00:00Z' } });
    const value = (fallbackAccountId) => routing({ accounts: [main, account(MINE)], fallbackAccountId });

    assert.equal(standInOf(value(null), 'observations', main), undefined);
    assert.equal(standInOf(value(MINE), 'observations', main).id, MINE);
    assert.equal(standInOf(value(MINE), 'threads', main), undefined);
});

test('counts down to a reset and tells how much of the window has passed', () => {
    const now = Date.parse('2026-01-01T00:00:00Z');

    assert.equal(timeLeft('2026-01-03T04:10:00Z', now), '2 d 4 h');
    assert.equal(timeLeft('2026-01-01T03:10:00Z', now), '3 h 10 min');
    assert.equal(timeLeft('2026-01-01T00:12:00Z', now), '12 min');
    assert.equal(timeLeft('2025-12-31T23:00:00Z', now), 'a moment');
    assert.equal(windowPassed('five_hour', '2026-01-01T01:00:00Z', now), 0.8);
    assert.equal(windowPassed('seven_day', '2026-02-01T00:00:00Z', now), 0);
});
