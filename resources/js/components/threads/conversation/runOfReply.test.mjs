import assert from 'node:assert/strict';
import { test } from 'node:test';
import { runOfReply } from './runOfReply.ts';

const run = (runId, afterSequence, isActive = false) => ({ runId, afterSequence, isActive });

test('a reply at or before a run boundary belongs to the first run that reaches it', () => {
    const runs = [run('1', 5), run('2', 9)];

    assert.equal(runOfReply(runs, 4).runId, '1');
    assert.equal(runOfReply(runs, 5).runId, '1');
    assert.equal(runOfReply(runs, 6).runId, '2');
});

test('a reply after the last known run boundary belongs to the active run', () => {
    const runs = [run('1', 5), run('2', 9, true)];

    assert.equal(runOfReply(runs, 12).runId, '2');
});

test('a reply after the last boundary of a finished run belongs to no run', () => {
    assert.equal(runOfReply([run('1', 5)], 8), undefined);
    assert.equal(runOfReply([], 8), undefined);
});
