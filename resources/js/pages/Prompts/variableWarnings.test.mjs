import assert from 'node:assert/strict';
import test from 'node:test';
import { computeVariableWarnings } from './variableWarnings.ts';

test('warns about unknown and unused variables, but not about the loop variables of the template', () => {
    const content = '@foreach($steps as $step)\n{!! $step !!}\n@endforeach\n@forelse($failures as $name => $failure)\n{{ $name }} {{ $failure }} {{ $ghost }}\n@endforelse';

    assert.deepEqual(computeVariableWarnings(content, ['steps', 'failures', 'repoName']), { unused: ['repoName'], unknown: ['ghost'] });
});
