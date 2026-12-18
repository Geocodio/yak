import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canRoute, routeCount, standInOf, stopBanners, teamRoutesOn, undoOf, visibleRows, withChanges } from './routes.ts';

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
