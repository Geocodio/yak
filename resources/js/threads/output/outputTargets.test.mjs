import assert from 'node:assert/strict';
import { test } from 'node:test';
import { appWords, currentVersion, isVersionKept, outputTargets, pickerTargets, sharedFileForPath, targetFor } from './outputTargets.ts';

const preview = (threadId, title = 'Thread') => ({ threadId, title, kind: 'thread', url: null, state: 'ready', canRestore: false });
const file = (id, name, overrides = {}) => ({ id, name, kind: 'report', keptFromVersion: 1, versions: [], url: `/files/${id}`, ...overrides });

test('lists the running app, sub-threads, then shared HTML files only', () => {
    const targets = outputTargets(
        'main',
        [preview('main', 'Main'), preview('sub1', 'Billing')],
        [file('f1', 'a.html'), file('f2', 'chart.png', { kind: 'image' }), file('f3', 'b.html')],
    );

    assert.deepEqual(targets.map((target) => target.id), ['app', 'thread:sub1', 'file:f1', 'file:f3']);
    assert.equal(targets[1].threadId, 'sub1');
    assert.equal(targets[0].threadId, 'main');
    assert.equal(targets[2].title, 'a.html');
    assert.equal(targets[2].version, 1);
});

test('has one target when there is no shared HTML file', () => {
    const targets = outputTargets('main', [preview('main')], [file('f2', 'chart.png', { kind: 'image' })]);

    assert.equal(targets.length, 1);
    assert.equal(targets[0].id, 'app');
});

test('lists the two pages of an open choice as one entry above the other files', () => {
    const targets = outputTargets('main', [preview('main')], [file('f1', 'a.html'), file('f2', 'notes.html'), file('f3', 'b.html')]);

    assert.deepEqual(pickerTargets(targets, ['f2', 'f3']).map(({ id, kind }) => [id, kind]), [['app', 'app'], ['file:f2', 'choice'], ['file:f1', 'file']]);
    assert.deepEqual(pickerTargets(targets, []), targets);
});

test('knows which versions Yak kept', () => {
    const later = (version) => ({ version, anchorSequence: null, createdAt: '', sizeBytes: 1, askedBy: [] });

    assert.equal(currentVersion(file('f', 'a.html')), 1);
    assert.equal(currentVersion(file('f', 'a.html', { versions: [later(2), later(3)] })), 3);
    const changed = { versions: [later(2), later(3)] };
    const kept = (overrides) => [1, 2, 3].filter((version) => isVersionKept(file('f', 'a.html', { ...changed, ...overrides }), version));
    assert.deepEqual(kept({}), [1, 2, 3]);
    assert.deepEqual(kept({ keptFromVersion: 2 }), [2, 3]);
    assert.deepEqual(kept({ keptFromVersion: null }), [3]);
});

test('finds a shared file from its sandbox path', () => {
    const files = [file('f1', 'a.html'), file('f2', 'chart.png', { kind: 'image' })];

    assert.equal(sharedFileForPath('.yak-artifacts/shared/a.html', files)?.id, 'f1');
    assert.equal(sharedFileForPath('x/.yak-artifacts/shared/a.html', files)?.id, 'f1');
    assert.equal(sharedFileForPath('.yak-artifacts/shared/chart.png', files), null);
    assert.equal(sharedFileForPath('src/a.html', files), null);
    assert.equal(sharedFileForPath('.yak-artifacts/shared/b.html', files), null);
});

test('falls back to the first target', () => {
    const targets = outputTargets('main', [preview('main')], [file('f1', 'a.html')]);

    assert.equal(targetFor(targets, 'file:f1').id, 'file:f1');
    assert.equal(targetFor(targets, 'file:gone').id, 'app');
});

test('leaves the running app out when the repository has no preview manifest and a shared file can be shown', () => {
    const noManifest = { ...preview('main', 'Main'), state: 'no_manifest' };

    assert.deepEqual(outputTargets('main', [noManifest], [file('f1', 'a.html')]).map((target) => target.id), ['file:f1']);
    assert.deepEqual(outputTargets('main', [noManifest], []).map((target) => target.id), ['app']);
    assert.deepEqual(outputTargets('main', [{ ...noManifest, state: 'invalid_manifest' }], [file('f1', 'a.html')]).map((target) => target.id), ['app', 'file:f1']);
});

test('leaves the running app out when the thread has no repository and a shared file can be shown', () => {
    assert.deepEqual(outputTargets('main', [preview('main')], [file('f1', 'a.html')], false).map((target) => target.id), ['file:f1']);
    assert.deepEqual(outputTargets('main', [preview('main')], [], false).map((target) => target.id), ['app']);
    assert.deepEqual(outputTargets('main', [preview('main'), preview('sub')], [], false).map((target) => target.id), ['thread:sub']);
});

test('an idea lists only the apps that open, also without a repository', () => {
    const at = (threadId, state) => ({ ...preview(threadId), state });
    const ids = (targets, files = [file('f1', 'a.html')]) => outputTargets('main', targets, files, false, true).map((target) => target.id);

    for (const state of ['no_manifest', 'invalid_manifest', 'closed', 'destroyed', 'local_machine']) {
        assert.deepEqual(ids([at('main', state), at('sub', state)]), ['file:f1'], state);
    }

    for (const state of ['ready', 'sandbox_asleep', 'waking_sandbox', 'starting_dev_server', 'waiting_for_slot', 'failing']) {
        assert.deepEqual(ids([at('main', state), at('sub', state)]), ['app', 'thread:sub', 'file:f1'], state);
    }

    assert.deepEqual(ids([at('main', 'no_manifest')], []), ['app']);
});

test('an idea offers the removed app of a build that can be restored, and never its own', () => {
    const removed = (threadId, canRestore) => ({ ...preview(threadId), state: 'destroyed', canRestore });
    const ids = (targets) => outputTargets('main', targets, [file('f1', 'a.html')], false, true).map((target) => target.id);

    assert.deepEqual(ids([removed('main', true), removed('build', true), removed('other', false)]), ['file:f1', 'thread:build']);
    // Without a page the own app stands in for the empty picture, and stays first.
    assert.deepEqual(outputTargets('main', [removed('main', true), removed('build', true)], [], false, true).map((target) => target.id), ['app', 'thread:build']);
});

test('an app is called running only while it runs', () => {
    assert.equal(appWords('ready'), 'Running app');
    assert.equal(appWords('sandbox_asleep'), 'Sleeping app');
    assert.equal(appWords('destroyed'), 'Removed app');
    assert.equal(appWords('starting_dev_server'), 'App');
});
