import assert from 'node:assert/strict';
import { test } from 'node:test';
import { threadDataActions } from './threadDataActions.ts';

const thread = (extra = {}) => ({ id: 'abc', branch: 'yak/work', previewUrl: 'https://p.example.com', pullRequestUrl: 'https://github.com/a/b/pull/1', ...extra });
const find = (actions, id) => actions.find((action) => action.id === id);

test('a thread with a preview and a pull request has runnable open actions bound to their shortcuts', () => {
    const actions = threadDataActions(thread());
    const preview = find(actions, 'thread-open-preview');
    assert.equal(preview.shortcut, 'openPreview');
    assert.equal(preview.unavailable, undefined);
    assert.equal(typeof preview.run, 'function');
    const pullRequest = find(actions, 'thread-open-pull-request');
    assert.equal(pullRequest.shortcut, 'openPullRequest');
    assert.equal(pullRequest.unavailable, undefined);
    assert.ok(find(actions, 'thread-copy-link'));
});

test('no preview url makes Open preview unavailable with a reason', () => {
    const preview = find(threadDataActions(thread({ previewUrl: null })), 'thread-open-preview');
    assert.equal(preview.unavailable, 'This thread has no preview yet');
});

test('no pull request makes Open pull request unavailable with a reason', () => {
    const pullRequest = find(threadDataActions(thread({ pullRequestUrl: null })), 'thread-open-pull-request');
    assert.equal(pullRequest.unavailable, 'This thread has no pull request yet');
});

test('no branch leaves out Copy branch name', () => {
    assert.equal(find(threadDataActions(thread({ branch: null })), 'thread-copy-branch'), undefined);
    assert.ok(find(threadDataActions(thread()), 'thread-copy-branch'));
});

test('two targets with a url give a step of targets, one target gives a plain run', async () => {
    const targets = [
        { title: 'Web', url: 'https://web.example.com' },
        { title: 'Docs', url: 'https://docs.example.com' },
        { title: 'Idle', url: null },
    ];
    const stepped = find(threadDataActions(thread({ previewTargets: targets })), 'thread-open-preview');
    assert.equal(stepped.run, undefined);
    const items = await stepped.steps.items('');
    assert.deepEqual(items.map((item) => item.label), ['Web', 'Docs']);
    assert.equal(typeof items[0].run, 'function');

    const single = find(threadDataActions(thread({ previewTargets: targets.slice(0, 1) })), 'thread-open-preview');
    assert.equal(single.steps, undefined);
    assert.equal(typeof single.run, 'function');
});

test('open all is bound to G O, opens only live pull requests and is unavailable without any', () => {
    const live = { url: 'https://github.com/a/b/pull/1', state: 'open' };
    const merged = { url: 'https://github.com/a/b/pull/2', state: 'merged' };
    const withLive = find(threadDataActions(thread({ familyPullRequests: [merged, live] })), 'thread-open-all-pull-requests');
    assert.equal(withLive.shortcut, 'openAllPullRequests');
    assert.equal(withLive.unavailable, undefined);
    const none = find(threadDataActions(thread({ familyPullRequests: [merged] })), 'thread-open-all-pull-requests');
    assert.equal(none.unavailable, 'This thread has no open pull requests');
});

test('a search result carries neither the open all action nor the board keys', () => {
    const ids = threadDataActions(thread()).map((action) => action.id);
    assert.ok(!ids.includes('thread-open-all-pull-requests'));
    assert.ok(!ids.includes('thread-start-plan'));
});

test('board keys are unavailable without a board and tell the board what to do through a window event', () => {
    const noBoard = threadDataActions(thread({ board: null }));
    assert.equal(find(noBoard, 'thread-next-board-row').unavailable, 'This thread has no board');
    const sent = [];
    globalThis.window = { dispatchEvent: (event) => sent.push(event.detail.command) };
    globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init.detail; } };
    const withBoard = threadDataActions(thread({ board: { canStart: true } }));
    find(withBoard, 'thread-start-plan').run();
    find(withBoard, 'thread-previous-board-row').run();
    assert.deepEqual(sent, ['start', 'previous']);
    assert.equal(find(threadDataActions(thread({ board: { canStart: false } })), 'thread-start-plan').unavailable, 'The plan has nothing to start');
});
