import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canCompare, currentVersion, outputTargets, pickerTargets, sharedFileForPath, targetFor } from './outputTargets.ts';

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

test('knows when Before and After can compare', () => {
    const later = (version) => ({ version, anchorSequence: null, createdAt: '', sizeBytes: 1, askedBy: [] });

    assert.equal(currentVersion(file('f', 'a.html')), 1);
    assert.equal(currentVersion(file('f', 'a.html', { versions: [later(2), later(3)] })), 3);
    assert.equal(canCompare(file('f', 'a.html')), false);
    assert.equal(canCompare(file('f', 'a.html', { versions: [later(2)] })), true);
    assert.equal(canCompare(file('f', 'a.html', { keptFromVersion: null, versions: [later(2)] })), false);
    assert.equal(canCompare(file('f', 'a.html', { keptFromVersion: 2, versions: [later(2)] })), false);
    assert.equal(canCompare(file('f', 'a.html', { keptFromVersion: 2, versions: [later(2), later(3)] })), true);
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
