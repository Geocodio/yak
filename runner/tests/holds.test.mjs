import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHoldTracker } from '../lib/holds.mjs';
import { withoutStdin } from '../lib/options.mjs';

const assistant = (id, input) => ({ type: 'assistant', message: { content: [{ type: 'text', text: 'x' }, { type: 'tool_use', id, name: 'Bash', input }] } });
const denial = (id, type = 'classifier') => ({ type: 'system', subtype: 'permission_denied', tool_name: 'Bash', tool_use_id: id, decision_reason_type: type, decision_reason: 'why', agent_id: 'a1' });

test('a denial writes one held line with the remembered input and its reason type', () => {
  const lines = [];
  const holds = createHoldTracker((line) => lines.push(line));
  holds.track(assistant('t1', { command: 'rm -rf x' }));
  holds.denied(denial('t1', 'rule'));
  holds.denied(denial('t1'));
  assert.deepEqual(lines, [{ type: 'runner', event: 'held', toolUseId: 't1', toolName: 'Bash', input: { command: 'rm -rf x' }, reasonType: 'rule', reason: 'why', agentId: 'a1' }]);
});

test('an escalation and a later denial of the same id write once', () => {
  const lines = [];
  const holds = createHoldTracker((line) => lines.push(line));
  holds.track(assistant('t2', { command: 'ls' }));
  holds.escalated('Bash', { command: 'ls' }, { toolUseID: 't2' });
  holds.denied(denial('t2'));
  assert.equal(lines.length, 1);
  assert.equal(lines[0].reasonType, null);
});

test('an escalation the safety check could not judge, or one that defaults to no, is a safety check', () => {
  for (const options of [{ autoModeUnchecked: true }, { defaultToNo: true }, { decisionReasonType: 'safetyCheck' }, { decision_reason_type: 'safetyCheck' }]) {
    const lines = [];
    createHoldTracker((line) => lines.push(line)).escalated('Bash', {}, { toolUseID: 't', ...options });
    assert.equal(lines[0].reasonType, 'safetyCheck', JSON.stringify(options));
  }
});

test('an escalation never takes a rule as its reason type', () => {
  const lines = [];
  createHoldTracker((line) => lines.push(line)).escalated('Bash', {}, { toolUseID: 't', decisionReasonType: 'rule' });
  assert.equal(lines[0].reasonType, null);
});

test('a denial of an unseen tool use still writes a line with empty input', () => {
  const lines = [];
  createHoldTracker((line) => lines.push(line)).denied(denial('t3'));
  assert.deepEqual(lines[0].input, {});
});

test('a refusal the result lists without a held line becomes a closed step, and nothing else does', () => {
  const lines = [];
  const holds = createHoldTracker((line) => lines.push(line));
  holds.track(assistant('t3', { command: 'git push --force' }));
  holds.denied(denial('t4'));
  holds.excuse('t5');
  holds.reconcile({ type: 'result', permission_denials: [
    { tool_name: 'Bash', tool_use_id: 't3', tool_input: { command: 'git push --force' } },
    { tool_name: 'Bash', tool_use_id: 't4', tool_input: {} },
    { tool_name: 'ExitPlanMode', tool_use_id: 't5', tool_input: {} },
    { tool_name: 'AskUserQuestion', tool_use_id: 't6', tool_input: {} },
  ] });
  assert.deepEqual(lines.slice(1), [{ type: 'runner', event: 'held', toolUseId: 't3', toolName: 'Bash', input: { command: 'git push --force' }, reasonType: 'rule', reason: null, agentId: null }]);
});

test('a held Bash step shows the command as Claude wrote it, without the stdin line the runner adds', () => {
  const lines = [];
  const holds = createHoldTracker((line) => lines.push(line));
  holds.escalated('Bash', { command: withoutStdin('git push'), timeout: 5 }, { toolUseID: 't1' });
  holds.reconcile({ permission_denials: [{ tool_use_id: 't2', tool_name: 'Bash', tool_input: { command: withoutStdin('rm x') } }] });
  assert.deepEqual(lines.map((line) => line.input), [{ command: 'git push', timeout: 5 }, { command: 'rm x' }]);
});
