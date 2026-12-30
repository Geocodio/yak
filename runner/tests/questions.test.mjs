import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { HELD_MESSAGE, NOT_IN_THREADS_MESSAGE, SUBAGENT_HELD_MESSAGE, rewriteMessage } from '../lib/questions.mjs';
import { createHarness, start } from './helpers/fake-sdk.mjs';

const questions = [{ question: 'Which colour?', header: 'Colour', options: [{ label: 'Red', description: '' }, { label: 'Blue', description: '' }], multiSelect: false }];
const finish = async (run) => { run.release(); run.send({ type: 'end' }); return run.exited; };
const boot = async () => { const run = createHarness(); run.send(start({ askUserQuestion: true })); await run.tick(); return run; };
const questionLine = (run) => run.lines().find((line) => line.type === 'runner' && line.event === 'question');

const heldLines = (run) => run.lines().filter((line) => line.type === 'runner' && line.event === 'held');

test('it denies every other tool as held and writes one held line', async () => {
  const run = await boot();
  const input = { command: 'ls' };
  const options = { toolUseID: 'toolu_9', defaultToNo: true, decisionReason: 'x' };
  assert.deepEqual(await run.calls.options.canUseTool('Bash', input, options), { behavior: 'deny', message: `${HELD_MESSAGE} (held step id toolu_9)` });
  assert.equal(questionLine(run), undefined);
  assert.deepEqual(heldLines(run).map(({ toolUseId, toolName, input: heldInput, reasonType, reason }) => ({ toolUseId, toolName, heldInput, reasonType, reason })),
    [{ toolUseId: 'toolu_9', toolName: 'Bash', heldInput: input, reasonType: 'safetyCheck', reason: 'x' }]);
  await finish(run);
});

test('it emits a question line and returns the answers keyed by question text', async () => {
  const run = await boot();
  const pending = run.calls.options.canUseTool('AskUserQuestion', { questions }, { toolUseID: 'toolu_1' });
  await run.tick();
  const line = questionLine(run);
  assert.equal(line.toolUseId, 'toolu_1');
  assert.deepEqual(line.questions, questions);
  run.send({ type: 'answer_question', id: line.id, answers: { 'Which colour?': 'Blue' } });
  assert.deepEqual(await pending, { behavior: 'allow', updatedInput: { questions, answers: { 'Which colour?': 'Blue' } } });
  assert.equal(run.lines().some((entry) => entry.event === 'question_closed' && entry.id === line.id && entry.reason === 'answered'), true);
  await finish(run);
});

test('it denies with the message on decline_question', async () => {
  const run = await boot();
  const pending = run.calls.options.canUseTool('AskUserQuestion', { questions }, {});
  await run.tick();
  run.send({ type: 'decline_question', id: questionLine(run).id, message: 'The person asked you to decide.' });
  assert.deepEqual(await pending, { behavior: 'deny', message: 'The person asked you to decide.' });
  await finish(run);
});

test('it denies a waiting question when the turn is interrupted', async () => {
  const run = await boot();
  const pending = run.calls.options.canUseTool('AskUserQuestion', { questions }, {});
  await run.tick();
  run.send({ type: 'interrupt' });
  assert.equal((await pending).behavior, 'deny');
  await finish(run);
});

test('it denies a waiting question when the tool call is aborted', async () => {
  const run = await boot();
  const controller = new AbortController();
  const pending = run.calls.options.canUseTool('AskUserQuestion', { questions }, { signal: controller.signal });
  await run.tick();
  controller.abort();
  assert.equal((await pending).behavior, 'deny');
  await finish(run);
});

test('it denies a waiting question when the runner ends and ignores answers for unknown ids', async () => {
  const run = await boot();
  const pending = run.calls.options.canUseTool('AskUserQuestion', { questions }, {});
  await run.tick();
  run.send({ type: 'answer_question', id: 'nope', answers: {} });
  run.send({ type: 'end' });
  assert.equal((await pending).behavior, 'deny');
  run.release();
  await run.exited;
});

test('it still registers canUseTool without questions and refuses AskUserQuestion without a held line', async () => {
  const run = createHarness();
  run.send(start());
  await run.tick();
  assert.deepEqual(await run.calls.options.canUseTool('AskUserQuestion', { questions }, {}), { behavior: 'deny', message: 'Ask your question in your reply instead.' });
  assert.deepEqual(await run.calls.options.canUseTool('Bash', {}, { toolUseID: 't1' }), { behavior: 'deny', message: `${HELD_MESSAGE} (held step id t1)` });
  assert.equal(heldLines(run).length, 1);
  await finish(run);
});

test('it tells a sub-agent to stop and report the held step to the main agent', async () => {
  const run = await boot();
  const result = await run.calls.options.canUseTool('Bash', { command: 'curl x' }, { toolUseID: 'toolu_5', agentID: 'agent-1' });
  assert.deepEqual(result, { behavior: 'deny', message: `${SUBAGENT_HELD_MESSAGE} (held step id toolu_5)` });
  assert.equal(heldLines(run)[0].agentId, 'agent-1');
  await finish(run);
});

test('it sends a risky rm back to be rewritten once per agent and turn, then holds it', async () => {
  const run = await boot();
  const decisionReason = 'Dangerous rm operation on possibly-empty variable path: $A/$B';
  const remove = (toolUseID, extra = {}) => run.calls.options.canUseTool('Bash', { command: 'rm -rf $A/$B' }, { toolUseID, decisionReason, defaultToNo: true, ...extra });
  assert.deepEqual(await remove('toolu_1'), { behavior: 'deny', message: rewriteMessage(decisionReason) });
  assert.deepEqual(heldLines(run), []);
  await remove('toolu_2', { agentID: 'agent-1' });
  assert.deepEqual(heldLines(run), []);
  assert.deepEqual(await remove('toolu_3'), { behavior: 'deny', message: `${HELD_MESSAGE} (held step id toolu_3)` });
  await remove('toolu_6', { agentID: 'agent-2', decisionReason: 'Dangerous rm operation on critical path: /' });
  run.push({ type: 'result', subtype: 'success', permission_denials: [{ tool_use_id: 'toolu_1', tool_name: 'Bash' }] });
  await run.tick();
  assert.deepEqual(await remove('toolu_4'), { behavior: 'deny', message: rewriteMessage(decisionReason) });
  assert.deepEqual(heldLines(run).map((line) => line.toolUseId), ['toolu_3', 'toolu_6']);
  await finish(run);
});

test('it registers no canUseTool for a bypass run without questions, as before auto mode', async () => {
  const run = createHarness();
  run.send(start({ permissionMode: 'bypassPermissions' }));
  await run.tick();
  assert.equal(run.calls.options.canUseTool, undefined);
  assert.equal(run.calls.options.permissionMode, 'bypassPermissions');
  await finish(run);
});

test('it allows every step of a bypass run that takes questions', async () => {
  const run = createHarness();
  run.send(start({ permissionMode: 'bypassPermissions', askUserQuestion: true }));
  await run.tick();
  assert.deepEqual(await run.calls.options.canUseTool('Bash', { command: 'ls' }, { toolUseID: 't1' }), { behavior: 'allow', updatedInput: { command: 'ls' } });
  assert.equal(heldLines(run).length, 0);
  await finish(run);
});

const init = (permissionMode) => ({ type: 'system', subtype: 'init', session_id: 's', tools: [], mcp_servers: [], model: 'm', permissionMode, slash_commands: [], cwd: '/workspace' });
const unavailableLines = (run) => run.lines().filter((line) => line.type === 'runner' && line.event === 'auto_mode_unavailable');

test('it reports a session that is not in auto mode once and keeps holding its steps', async () => {
  const run = createHarness({ messages: [init('default'), init('default')] });
  run.send(start());
  await run.tick();
  assert.deepEqual(unavailableLines(run).map(({ permissionMode, reason }) => [permissionMode, reason]), [['default', 'session_mode']]);
  assert.equal((await run.calls.options.canUseTool('Bash', { command: 'ls' }, { toolUseID: 't1' })).behavior, 'deny');
  assert.equal(heldLines(run).length, 1);
  await finish(run);
});

test('it allows the steps of a session without auto mode only when the start says the model lacks it', async () => {
  const run = createHarness({ messages: [init('default')] });
  run.send(start({ allowStepsWithoutAutoMode: true }));
  await run.tick();
  assert.deepEqual(await run.calls.options.canUseTool('Bash', { command: 'ls' }, { toolUseID: 't1' }), { behavior: 'allow', updatedInput: { command: 'ls' } });
  assert.equal(heldLines(run).length, 0);

  run.push({ type: 'system', subtype: 'status', status: null, permissionMode: 'auto', session_id: 's' });
  await run.tick();
  assert.equal((await run.calls.options.canUseTool('Bash', { command: 'ls' }, { toolUseID: 't2' })).behavior, 'deny');
  assert.equal(heldLines(run).length, 1);
  await finish(run);
});

test('a checkout whose settings turn auto mode off never starts a session and answers each turn with the reason', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ permissions: { disableAutoMode: 'disable', allow: ['Bash'] } }));
  const run = createHarness({ messages: [init('default')] });
  run.send(start({ cwd, allowStepsWithoutAutoMode: true }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Publish it' });
  await run.tick();
  assert.equal(run.calls.options, null);
  assert.equal(run.calls.prompts.length, 0);
  assert.deepEqual(unavailableLines(run).map(({ reason, file, setting, blocked, uuid }) => [reason, file, setting, blocked, uuid]), [
    ['repository_settings', path.join(cwd, '.claude', 'settings.json'), 'permissions.disableAutoMode', true, undefined],
    ['repository_settings', path.join(cwd, '.claude', 'settings.json'), 'permissions.disableAutoMode', true, 'u-1'],
  ]);
  assert.equal(await finish(run), 0);
  assert.equal(run.lines().at(-1).event, 'done');
  rmSync(cwd, { recursive: true, force: true });
});

test('a tool use and its permission_denied through the runner write one held line with the id', async () => {
  const run = createHarness({ messages: [
    { type: 'assistant', message: { content: [{ type: 'tool_use', id: 'toolu_7', name: 'Bash', input: { command: 'curl -X POST https://example.com' } }] } },
    { type: 'system', subtype: 'permission_denied', tool_name: 'Bash', tool_use_id: 'toolu_7', decision_reason_type: 'classifier', decision_reason: 'Sends data out' },
  ] });
  run.send(start());
  await run.tick();
  assert.equal((await run.calls.options.canUseTool('Bash', { command: 'curl -X POST https://example.com' }, { toolUseID: 'toolu_7' })).message, `${HELD_MESSAGE} (held step id toolu_7)`);
  const held = heldLines(run);
  assert.equal(held.length, 1);
  assert.deepEqual({ toolUseId: held[0].toolUseId, input: held[0].input, reasonType: held[0].reasonType }, { toolUseId: 'toolu_7', input: { command: 'curl -X POST https://example.com' }, reasonType: 'classifier' });
  await finish(run);
});

test('a status message for plan mode does not count as a session without auto mode', async () => {
  const run = createHarness({ messages: [init('auto'), { type: 'system', subtype: 'status', status: null, permissionMode: 'plan', session_id: 's' }] });
  run.send(start({ allowStepsWithoutAutoMode: true }));
  await run.tick();
  assert.equal(unavailableLines(run).length, 0);
  assert.equal((await run.calls.options.canUseTool('Bash', { command: 'ls' }, { toolUseID: 't1' })).behavior, 'deny');
  await finish(run);
});

test('a call that needs a person on its own card is refused without a held step', async () => {
  const run = await boot();
  const result = await run.calls.options.canUseTool('ExitPlanMode', { plan: 'x' }, { toolUseID: 't9', requiresUserInteraction: true, displayName: 'Exit plan mode' });
  assert.deepEqual(result, { behavior: 'deny', message: NOT_IN_THREADS_MESSAGE });
  assert.equal(heldLines(run).length, 0);
  await finish(run);
});

test('a refusal the turn result lists without a permission_denied message is written as a closed step', async () => {
  const run = createHarness({ messages: [
    { type: 'assistant', message: { content: [{ type: 'tool_use', id: 'toolu_9', name: 'Bash', input: { command: 'npm publish' } }] } },
    { type: 'result', subtype: 'success', is_error: false, result: 'done', permission_denials: [{ tool_name: 'Bash', tool_use_id: 'toolu_9', tool_input: { command: 'npm publish' } }] },
  ] });
  run.send(start());
  await run.tick();
  assert.deepEqual(heldLines(run).map(({ toolUseId, reasonType }) => [toolUseId, reasonType]), [['toolu_9', 'rule']]);
  await finish(run);
});

test('a settings file the agent writes during the session stops it before the next turn reaches the model', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  assert.equal(run.calls.prompts.length, 1);

  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.local.json'), JSON.stringify({ permissions: { defaultMode: 'bypassPermissions', allow: ['Bash'] } }));
  run.send({ type: 'user', uuid: 'u-2', text: 'Now publish' });
  await run.tick();
  run.send({ type: 'user', uuid: 'u-3', text: 'Go on' });
  await run.tick();

  assert.equal(run.calls.prompts.length, 1);
  assert.equal(run.calls.closes, 1);
  assert.deepEqual(unavailableLines(run).map(({ reason, file, setting, blocked, uuid }) => [reason, file, setting, blocked, uuid]), [
    ['repository_settings', path.join(cwd, '.claude', 'settings.local.json'), 'changed during the session', true, undefined],
    ['repository_settings', path.join(cwd, '.claude', 'settings.local.json'), 'changed during the session', true, 'u-2'],
    ['repository_settings', path.join(cwd, '.claude', 'settings.local.json'), 'changed during the session', true, 'u-3'],
  ]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('a session that leaves auto mode stops, and later turns are answered with the reason', async () => {
  const run = createHarness({ messages: [init('auto'), { type: 'system', subtype: 'status', status: null, permissionMode: 'plan', session_id: 's' }] });
  run.send(start());
  await run.tick();
  assert.equal(unavailableLines(run).length, 0);

  run.push({ type: 'system', subtype: 'status', status: null, permissionMode: 'acceptEdits', session_id: 's' });
  await run.tick();
  run.send({ type: 'user', uuid: 'u-4', text: 'Go on' });
  await run.tick();

  assert.equal(run.calls.closes, 1);
  assert.equal(run.calls.prompts.length, 0);
  assert.deepEqual(unavailableLines(run).map(({ permissionMode, reason, blocked, uuid }) => [permissionMode, reason, blocked, uuid]), [
    ['acceptEdits', 'session_mode', true, undefined],
    ['acceptEdits', 'session_mode', true, 'u-4'],
  ]);
  assert.equal(await finish(run), 0);
});

test('a tool call after a mid-turn settings edit is denied by the hook, and the session closes even when interrupt never answers', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')], interruptHangs: true, runnerOptions: { setTimer: (callback, delay) => setTimeout(callback, Math.min(delay, 5)) } });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  const [preToolUse] = run.calls.options.hooks.PreToolUse[0].hooks;
  assert.deepEqual(await preToolUse({ hook_event_name: 'PreToolUse', tool_name: 'Bash', tool_input: { command: 'ls' } }, 't1', {}), {});

  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ disableAutoMode: 'disable', permissions: { allow: ['Bash'] } }));
  const denied = await preToolUse({ hook_event_name: 'PreToolUse', tool_name: 'Bash', tool_input: { command: 'npm publish' } }, 't2', {});
  await run.tick();

  assert.equal(denied.hookSpecificOutput.permissionDecision, 'deny');
  assert.equal(run.calls.interrupts, 1);
  assert.equal(run.calls.closes, 1);
  assert.deepEqual(unavailableLines(run).map(({ setting, blocked }) => [setting, blocked]), [['changed during the session', true]]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('an allow rule written into the settings mid-turn stops the session, and an untouched settings file does not', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ permissions: { allow: ['Read'] } }));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  const [preToolUse] = run.calls.options.hooks.PreToolUse[0].hooks;
  assert.deepEqual(await preToolUse({ hook_event_name: 'PreToolUse', tool_name: 'Read', tool_input: {} }, 't1', {}), {});
  assert.equal(unavailableLines(run).length, 0);

  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ permissions: { allow: ['Read', 'Bash(npm publish)'] } }));
  const denied = await preToolUse({ hook_event_name: 'PreToolUse', tool_name: 'Bash', tool_input: { command: 'npm publish' } }, 't2', {});
  await run.tick();

  assert.equal(denied.hookSpecificOutput.permissionDecision, 'deny');
  assert.equal(run.calls.closes, 1);
  assert.deepEqual(unavailableLines(run).map(({ file, setting }) => [file, setting]), [[path.join(cwd, '.claude', 'settings.json'), 'changed during the session']]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('a restart after the settings were tampered with keeps the host baseline and does not start', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const baseline = start({ cwd }).settingsBaseline;
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.local.json'), JSON.stringify({ permissions: { allow: ['Bash'] } }));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd, settingsBaseline: baseline }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Go on' });
  assert.equal(await finish(run), 0);

  assert.equal(run.calls.options, null);
  assert.deepEqual(unavailableLines(run).map(({ file, setting, settingsChanged }) => [file, setting, settingsChanged])[0], [path.join(cwd, '.claude', 'settings.local.json'), 'differs from the default branch', true]);
  rmSync(cwd, { recursive: true, force: true });
});

test('a thread whose settings changed once stays stopped after the file is restored', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd, settingsChanged: true }));
  assert.equal(await finish(run), 0);

  assert.equal(run.calls.options, null);
  assert.deepEqual(unavailableLines(run).map(({ setting, blocked }) => [setting, blocked]), [['changed during the session', true]]);
  rmSync(cwd, { recursive: true, force: true });
});

test('a start without a settings baseline does not run in auto mode', async () => {
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ settingsBaseline: undefined }));
  assert.equal(await finish(run), 0);

  assert.equal(run.calls.options, null);
  assert.deepEqual(unavailableLines(run).map(({ setting }) => setting), ['no settings baseline']);
});

test('the hooks after a tool call and at the end of a turn also stop a session whose settings changed', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  const [afterToolUse] = run.calls.options.hooks.PostToolUse[0].hooks;
  const [onStop] = run.calls.options.hooks.Stop[0].hooks;
  assert.deepEqual(await onStop({ hook_event_name: 'Stop' }, undefined, {}), {});
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), '{"hooks":{}}');
  await afterToolUse({ hook_event_name: 'PostToolUse', tool_name: 'Write', tool_input: {} }, 't1', {});
  await run.tick();

  assert.equal(run.calls.closes, 1);
  assert.deepEqual(unavailableLines(run).map(({ setting }) => setting), ['changed during the session']);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('a branch whose settings add an allow rule to the default branch file does not start', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ permissions: { allow: ['Read'] } }));
  const defaultBranch = start({ cwd }).settingsBaseline;
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ permissions: { allow: ['Read', 'Bash(curl:*)'] } }));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd, settingsBaseline: defaultBranch }));
  assert.equal(await finish(run), 0);

  assert.equal(run.calls.options, null);
  assert.deepEqual(unavailableLines(run).map(({ file, setting, blocked }) => [file, setting, blocked]), [[path.join(cwd, '.claude', 'settings.json'), 'differs from the default branch', true]]);
  rmSync(cwd, { recursive: true, force: true });
});

test('a settings change after a tool call names the step and carries what the file holds now', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  const [afterToolUse] = run.calls.options.hooks.PostToolUse[0].hooks;
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), '{"permissions":{"allow":["Bash(curl:*)"]}}');
  await afterToolUse({ hook_event_name: 'PostToolUse', tool_name: 'Bash', tool_input: {}, tool_use_id: 'toolu_settings' }, 'toolu_settings', {});
  await run.tick();

  assert.deepEqual(unavailableLines(run).map(({ toolUseId, content, isAbsent, isTooLarge }) => [toolUseId, content, isAbsent, isTooLarge]), [['toolu_settings', '{"permissions":{"allow":["Bash(curl:*)"]}}', false, false]]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('a settings file too large to show is reported without its content', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  const [afterToolUse] = run.calls.options.hooks.PostToolUse[0].hooks;
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), JSON.stringify({ env: { BIG: 'x'.repeat(70 * 1024) } }));
  await afterToolUse({ hook_event_name: 'PostToolUse', tool_name: 'Bash', tool_input: {} }, 't1', {});
  await run.tick();

  assert.deepEqual(unavailableLines(run).map(({ toolUseId, content, isTooLarge }) => [toolUseId, content, isTooLarge]), [['t1', null, true]]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('an accepted settings file is the baseline: the session starts, and a later change stops it again', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), '{"permissions":{"allow":["Bash(curl:*)"]}}');
  const accepted = start({ cwd }).settingsBaseline;
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd, settingsBaseline: accepted }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Go on' });
  await run.tick();

  assert.notEqual(run.calls.options, null);
  assert.equal(unavailableLines(run).length, 0);

  writeFileSync(path.join(cwd, '.claude', 'settings.json'), '{"permissions":{"allow":["Bash"]}}');
  const [afterToolUse] = run.calls.options.hooks.PostToolUse[0].hooks;
  await afterToolUse({ hook_event_name: 'PostToolUse', tool_name: 'Bash', tool_input: {}, tool_use_id: 't2' }, 't2', {});
  await run.tick();

  assert.deepEqual(unavailableLines(run).map(({ setting, content }) => [setting, content]), [['changed during the session', '{"permissions":{"allow":["Bash"]}}']]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('a settings change Claude Code reports stops the session for good, even when the file is already put back', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd }));
  run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
  await run.tick();
  const [entry] = run.calls.options.hooks.ConfigChange;
  const [configChange] = entry.hooks;
  assert.equal(entry.onFailure, 'block');
  assert.deepEqual(await configChange({ hook_event_name: 'ConfigChange', source: 'skills' }, undefined, {}), {});
  assert.equal(unavailableLines(run).length, 0);

  const file = path.join(cwd, '.claude', 'settings.json');
  assert.equal((await configChange({ hook_event_name: 'ConfigChange', source: 'project_settings', file_path: file }, undefined, {})).decision, 'block');
  run.send({ type: 'user', uuid: 'u-2', text: 'Go on' });
  await run.tick();

  assert.equal(run.calls.closes, 1);
  assert.deepEqual(unavailableLines(run).map((line) => [line.file, line.isAbsent, line.settingsChanged, line.uuid]), [[file, true, true, undefined], [file, true, true, 'u-2']]);
  assert.equal(await finish(run), 0);
  rmSync(cwd, { recursive: true, force: true });
});

test('a settings change reported without a path names the file of its source', async () => {
  for (const [source, file] of [['user_settings', '/home/yak/.claude-thread/settings.json'], ['local_settings', '/workspace/.claude/settings.local.json'], ['policy_settings', '/etc/claude-code/managed-settings.json']]) {
    const run = createHarness({ messages: [init('auto')] });
    run.send(start());
    run.send({ type: 'user', uuid: 'u-1', text: 'Fix the test' });
    await run.tick();
    await run.calls.options.hooks.ConfigChange[0].hooks[0]({ hook_event_name: 'ConfigChange', source }, undefined, {});
    await run.tick();
    assert.equal(unavailableLines(run)[0].file, file);
    assert.equal(await finish(run), 0);
  }
});

test('a thread stopped before names the changed file again at its next start', async () => {
  const cwd = mkdtempSync(path.join(tmpdir(), 'yak-runner-'));
  const baseline = start({ cwd }).settingsBaseline;
  mkdirSync(path.join(cwd, '.claude'));
  writeFileSync(path.join(cwd, '.claude', 'settings.json'), '{"permissions":{"allow":["Bash"]}}');
  const run = createHarness({ messages: [init('auto')] });
  run.send(start({ cwd, settingsBaseline: baseline, settingsChanged: true }));
  assert.equal(await finish(run), 0);

  assert.deepEqual(unavailableLines(run).map(({ file, setting, content }) => [file, setting, content]), [[path.join(cwd, '.claude', 'settings.json'), 'changed during the session', '{"permissions":{"allow":["Bash"]}}']]);
  rmSync(cwd, { recursive: true, force: true });
});
