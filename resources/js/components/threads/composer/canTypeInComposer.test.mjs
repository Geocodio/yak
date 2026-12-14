import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canTypeInComposer } from './canTypeInComposer.ts';

const open = { composerState: 'idle', isClosed: false, noticeKind: null, isEmbed: false };

test('an open thread with a working message box takes text', () => {
    assert.equal(canTypeInComposer(open), true);
    assert.equal(canTypeInComposer({ ...open, composerState: 'working' }), true);
    assert.equal(canTypeInComposer({ ...open, composerState: 'stopped' }), true);
});

test('a closed, blocked, read-only, stopped or embedded thread takes none', () => {
    for (const change of [{ composerState: 'disabled_closed' }, { composerState: 'disabled_blocked' }, { composerState: 'disabled_computer' }, { composerState: 'readonly' }, { composerState: 'legacy' }, { isClosed: true }, { noticeKind: 'repository_became_public' }, { isEmbed: true }]) {
        assert.equal(canTypeInComposer({ ...open, ...change }), false);
    }
});
