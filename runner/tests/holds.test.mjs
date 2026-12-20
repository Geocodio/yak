import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHoldTracker } from '../lib/holds.mjs';

const assistant = (id, input) => ({ type: 'assistant', message: { content: [{ type: 'text', text: 'x' }, { type: 'tool_use', id, name: 'Bash', input }] } });
const denial = (id) => ({ type: 'system', subtype: 'permission_denied', tool_name: 'Bash', tool_use_id: id, decision_reason_type: 'classifier', decision_reason: 'why', agent_id: 'a1' });

test('a denial writes one held line with the remembered input', () => {
  const lines = [];
  const holds = createHoldTracker((line) => lines.push(line));
  holds.track(assistant('t1', { command: 'rm -rf x' }));
  holds.denied(denial('t1'));
  holds.denied(denial('t1'));
  assert.deepEqual(lines, [{ type: 'runner', event: 'held', toolUseId: 't1', toolName: 'Bash', input: { command: 'rm -rf x' }, reasonType: 'classifier', reason: 'why', approvable: null, agentId: 'a1' }]);
});

test('an escalation and a later denial of the same id write once', () => {
  const lines = [];
  const holds = createHoldTracker((line) => lines.push(line));
  holds.track(assistant('t2', { command: 'ls' }));
  holds.escalated('Bash', { command: 'ls' }, { toolUseID: 't2', classifierApprovable: false });
  holds.denied(denial('t2'));
  assert.equal(lines.length, 1);
  assert.equal(lines[0].approvable, false);
});

test('a denial of an unseen tool use still writes a line with empty input', () => {
  const lines = [];
  createHoldTracker((line) => lines.push(line)).denied(denial('t3'));
  assert.deepEqual(lines[0].input, {});
});
