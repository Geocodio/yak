import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resetStepsDone, stepLabel } from './settingsStop.ts';

test('a reset ticks its steps off in order as the run moves on', () => {
    assert.equal(resetStepsDone(null), 0);
    assert.equal(resetStepsDone('Restoring the settings file'), 0);
    assert.equal(resetStepsDone('Ending the held steps'), 1);
    assert.equal(resetStepsDone('Starting a fresh session'), 2);
});

test('the step that changed the settings is named by its tool and file, or not at all while it is not loaded', () => {
    const entries = [
        { role: 'user', uuid: 'u1', text: 'Fix it' },
        { role: 'assistant', messageId: 'm1', blocks: [{ type: 'tool_use', id: 'toolu_1', name: 'Edit', input: { file_path: '/workspace/.claude/settings.json' } }, { type: 'tool_use', id: 'toolu_2', name: 'Bash', input: { command: 'cat /workspace/.claude/settings.json' } }] },
    ];

    assert.equal(stepLabel(entries, 'toolu_1'), 'Edit .claude/settings.json');
    assert.equal(stepLabel(entries, 'toolu_2'), 'Bash cat .claude/settings.json');
    assert.equal(stepLabel(entries, 'toolu_3'), null);
});
