import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { MANAGED_SETTINGS_FILES, buildOptions, changedSettingsFile, readAutoModeOverride, settingsFileContent, snapshotSettingsFiles } from '../lib/options.mjs';
import { start } from './helpers/fake-sdk.mjs';

test('it passes disallowedTools ScheduleWakeup CronCreate CronDelete CronList even when start omits them', () => {
  assert.deepEqual(buildOptions(start({ askUserQuestion: true }), {}).disallowedTools, ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList']);
  assert.deepEqual(buildOptions(start({ askUserQuestion: true, disallowedTools: ['CronList', 'WebSearch'] }), {}).disallowedTools, ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList', 'WebSearch']);
});

test('it disallows AskUserQuestion when the start takes no live questions', () => {
  assert.ok(buildOptions(start(), {}).disallowedTools.includes('AskUserQuestion'));
  assert.ok(!buildOptions(start({ askUserQuestion: true }), {}).disallowedTools.includes('AskUserQuestion'));
});

test('it passes effort only when start names one', () => {
  assert.equal(buildOptions(start({ effort: 'xhigh' }), {}).effort, 'xhigh');
  assert.equal('effort' in buildOptions(start({ effort: null }), {}), false);
});

test('it never passes budget or turn limits', () => {
  const options = buildOptions(start({ maxTurns: 3, maxBudgetUsd: 1 }), {});
  assert.equal('maxTurns' in options, false);
  assert.equal('maxBudgetUsd' in options, false);
});

test('it maps start.agents to options.agents', () => {
  const agents = { 'review-logic': { description: 'd', prompt: 'p', model: 'm', tools: ['Read'], maxTurns: 80 } };
  const options = buildOptions(start({ agents }), {});
  assert.deepEqual(options.agents, agents);
  assert.equal('perTaskStopAffordance' in options, false);
});

test('it leaves options.agents unset without start.agents', () => {
  assert.equal('agents' in buildOptions(start(), {}), false);
});

test('it defaults to auto mode without allowDangerouslySkipPermissions', () => {
  const options = buildOptions(start(), {});
  assert.equal(options.permissionMode, 'auto');
  assert.equal('allowDangerouslySkipPermissions' in options, false);
});

test('it sets allowDangerouslySkipPermissions only for bypassPermissions', () => {
  const options = buildOptions(start({ permissionMode: 'bypassPermissions' }), {});
  assert.equal(options.allowDangerouslySkipPermissions, true);
});

test('it reads mcp servers from the file named by mcpConfigPath', () => {
  const path = join(mkdtempSync(join(tmpdir(), 'mcp-')), 'mcp-config.json');
  writeFileSync(path, JSON.stringify({ mcpServers: { linear: { command: 'x' } } }));
  const options = buildOptions(start({ mcpConfigPath: path, mcpServers: { inline: { command: 'y' } } }), {}, { yak: { type: 'sdk' } });
  assert.deepEqual(options.mcpServers, { inline: { command: 'y' }, linear: { command: 'x' }, yak: { type: 'sdk' } });
});

test('it passes local plugins to the SDK only when the start line lists some', () => {
  const plugins = [{ type: 'local', path: '/opt/yak-plugins/security-guidance' }];
  assert.deepEqual(buildOptions(start({ plugins }), {}).plugins, plugins);
  assert.equal('plugins' in buildOptions(start({ plugins: [] }), {}), false);
  assert.equal('plugins' in buildOptions(start(), {}), false);
});

test('it sets systemPrompt preset claude_code with the append text and no snapshot', () => {
  assert.deepEqual(buildOptions(start({ appendSystemPrompt: 'extra' }), {}).systemPrompt, { type: 'preset', preset: 'claude_code', snapshot: false, append: 'extra' });
});

test('it renders the system prompt fresh on every request, also on resume and without an append', () => {
  assert.equal(buildOptions(start({ appendSystemPrompt: 'extra', resume: 'sess-1' }), {}).systemPrompt.snapshot, false);
  assert.deepEqual(buildOptions(start(), {}).systemPrompt, { type: 'preset', preset: 'claude_code', snapshot: false });
  assert.equal('systemPromptSnapshot' in buildOptions(start(), {}), false);
});

test('it passes resume only when set', () => {
  assert.equal('resume' in buildOptions(start(), {}), false);
  assert.equal(buildOptions(start({ resume: 'sess-1' }), {}).resume, 'sess-1');
});

test('it registers a SessionStart command hook through options.settings', () => {
  const hook = buildOptions(start(), {}).settings.hooks.SessionStart[0];
  assert.equal(hook.matcher, 'resume');
  assert.deepEqual(hook.hooks[0], { type: 'command', command: 'node /opt/yak-runner/hooks/environment-note.mjs' });
  assert.equal(buildOptions(start({ environmentNoteHookCommand: 'node x.mjs' }), {}).settings.hooks.SessionStart[0].hooks[0].command, 'node x.mjs');
});

test('it merges caller settings with the hook instead of replacing them', () => {
  const callerHook = { matcher: 'startup', hooks: [{ type: 'command', command: 'true' }] };
  const { settings } = buildOptions(start({ settings: { effortLevel: 'low', hooks: { SessionStart: [callerHook], Stop: [] } } }), {});
  assert.equal(settings.effortLevel, 'low');
  assert.deepEqual(settings.hooks.Stop, []);
  assert.equal(settings.hooks.SessionStart.length, 2);
  assert.equal(settings.hooks.SessionStart[0].matcher, 'resume');
  assert.deepEqual(settings.hooks.SessionStart[1], callerHook);
});

test('it turns the agent options on only with subagents', () => {
  const off = buildOptions(start(), {});
  for (const name of ['perTaskStopAffordance', 'forwardSubagentText', 'agentProgressSummaries', 'forwardNestedSubagentToolCalls']) assert.equal(name in off, false);
  const on = buildOptions(start({ subagents: true }), {});
  assert.equal(on.perTaskStopAffordance, true);
  assert.equal(on.forwardSubagentText, true);
  assert.equal(on.agentProgressSummaries, true);
  assert.equal('forwardNestedSubagentToolCalls' in on, false);
  assert.equal(buildOptions(start({ subagents: true, forwardNestedSubagentToolCalls: true }), {}).forwardNestedSubagentToolCalls, true);
});

test('it turns the SDK attribution off unless the caller sets it', () => {
  assert.deepEqual(buildOptions(start(), {}).settings.attribution, { commit: '', pr: '', sessionUrl: false });
  assert.equal(buildOptions(start({ settings: { attribution: false } }), {}).settings.attribution, false);
});

test('an auto mode run pins the default mode in its flag settings, keeping the caller permissions', () => {
  assert.deepEqual(buildOptions(start({ settings: { permissions: { allow: ['Read'] } } }), {}).settings.permissions, { allow: ['Read'], defaultMode: 'auto', deny: ['Edit(./.claude/settings.json)', 'Edit(./.claude/settings.local.json)'] });
  assert.equal(buildOptions(start({ permissionMode: 'bypassPermissions' }), {}).settings.permissions, undefined);
});

test('it finds a user or checkout setting that turns auto mode off, and lets another default mode be', () => {
  const files = (map) => (file) => { if (!(file in map)) throw Object.assign(new Error('missing'), { code: 'ENOENT' }); return map[file]; };
  assert.equal(readAutoModeOverride(start(), files({})), null);
  assert.equal(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': '{"permissions":{"defaultMode":"auto"}}' })), null);
  assert.deepEqual(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': '{"disableAutoMode":"disable"}' })), { file: '/workspace/.claude/settings.json', setting: 'disableAutoMode' });
  assert.equal(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': '{"permissions":{"defaultMode":"acceptEdits"}}' })), null);
  assert.deepEqual(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': '{"permissions":{"defaultMode":"acceptEdits","disableAutoMode":"disable"}}' })), { file: '/workspace/.claude/settings.json', setting: 'permissions.disableAutoMode' });
  assert.equal(readAutoModeOverride(start({ settingSources: ['user'] }), files({ '/workspace/.claude/settings.json': '{"disableAutoMode":"disable"}' })), null);
  assert.deepEqual(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': 'not json' })), { file: '/workspace/.claude/settings.json', setting: 'unreadable settings' });
  assert.deepEqual(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': '\uFEFF{"disableAutoMode":"disable"}' })), { file: '/workspace/.claude/settings.json', setting: 'disableAutoMode' });
  assert.equal(readAutoModeOverride(start(), files({ '/workspace/.claude/settings.json': '\uFEFF{"permissions":{"defaultMode":"auto"}}' })), null);
  assert.deepEqual(readAutoModeOverride(start(), () => { throw Object.assign(new Error('denied'), { code: 'EACCES' }); }), { file: '/home/yak/.claude-thread/settings.json', setting: 'unreadable settings' });
  assert.deepEqual(readAutoModeOverride(start(), files({ '/home/yak/.claude-thread/settings.json': '{"disableAutoMode":"disable"}' })), { file: '/home/yak/.claude-thread/settings.json', setting: 'disableAutoMode' });
});

test('it selects the thread writing style through options.settings only when the start line names one', () => {
  assert.equal(buildOptions(start({ outputStyle: { name: 'Concise', file: null } }), {}).settings.outputStyle, 'Concise');
  assert.equal('outputStyle' in buildOptions(start({ outputStyle: null }), {}).settings, false);
  assert.equal('outputStyle' in buildOptions(start(), {}).settings, false);
});

test('no hook of its own changes a tool call: auto mode holds a call that differs from the one it reviewed', () => {
  assert.equal(buildOptions(start(), {}).hooks, undefined);
  const hooks = { PreToolUse: [{ hooks: [async () => ({})] }] };
  assert.equal(buildOptions(start(), {}, {}, undefined, hooks).hooks, hooks);
});

test('managed settings are checked whatever sources a start loads, and their directory counts once it exists', () => {
  const line = start({ settingSources: ['user'] });
  const missing = () => { throw Object.assign(new Error('missing'), { code: 'ENOENT' }); };
  const baseline = snapshotSettingsFiles(line, missing);
  assert.deepEqual(Object.keys(baseline).slice(1), MANAGED_SETTINGS_FILES);
  assert.equal(changedSettingsFile(line, baseline, missing), null);
  assert.equal(changedSettingsFile(line, baseline, (file) => (file === MANAGED_SETTINGS_FILES[0] ? '{}' : missing())), MANAGED_SETTINGS_FILES[0]);
  assert.equal(changedSettingsFile(line, baseline, (file) => { throw Object.assign(new Error('directory'), { code: file === MANAGED_SETTINGS_FILES[1] ? 'EISDIR' : 'ENOENT' }); }), MANAGED_SETTINGS_FILES[1]);
});

test('a file with several states in the baseline may be as any of them', () => {
  const line = start({ settingSources: ['project'] });
  const [file] = Object.keys(snapshotSettingsFiles(line));
  const reads = (text) => (path) => { if (path === file) return text; throw Object.assign(new Error('missing'), { code: 'ENOENT' }); };
  const baseline = { ...snapshotSettingsFiles(line, reads('main')), [file]: [snapshotSettingsFiles(line, reads('main'))[file], snapshotSettingsFiles(line, reads('accepted'))[file]] };
  assert.equal(changedSettingsFile(line, baseline, reads('main')), null);
  assert.equal(changedSettingsFile(line, baseline, reads('accepted')), null);
  assert.equal(changedSettingsFile(line, baseline, reads('other')), file);
});

test('a settings file that is not UTF-8 is unreadable, and a byte order mark is kept', () => {
  assert.deepEqual(settingsFileContent('x', () => Buffer.from([0x7b, 0xff, 0x7d])), { content: null, isAbsent: false, isTooLarge: false });
  assert.equal(settingsFileContent('x', () => Buffer.from('\uFEFF{}')).content, '\uFEFF{}');
});

test('an auto mode run pins hooks on, over what the caller sets', () => {
  assert.equal(buildOptions(start({ settings: { disableAllHooks: true } }), {}).settings.disableAllHooks, false);
  assert.equal('disableAllHooks' in buildOptions(start({ permissionMode: 'bypassPermissions' }), {}).settings, false);
});

test('a conversation gets only the tools that Yak answers, and reads no file, setting or memory', () => {
  const connection = { type: 'sdk', name: 'reports' };
  const options = buildOptions(start({ conversation: true, cwd: '/ask/20001', appendSystemPrompt: 'You are Yak.', settingSources: ['user', 'project'], mcpConfigPath: '/does/not/exist.json', resume: 'old', permissionMode: 'bypassPermissions' }), {}, { yak: { type: 'sdk', name: 'yak' }, reports: connection });
  assert.deepEqual(options.tools, []);
  assert.equal(options.permissionMode, 'dontAsk');
  assert.deepEqual(options.allowedTools, ['mcp__yak', 'mcp__reports']);
  assert.deepEqual(options.settingSources, []);
  assert.deepEqual(options.settings.permissions.deny, ['Read', 'Read(//**)']);
  assert.equal(options.strictMcpConfig, true);
  assert.equal(options.persistSession, false);
  assert.equal(options.systemPrompt, 'You are Yak.');
  assert.equal('resume' in options, false);
  assert.equal('allowDangerouslySkipPermissions' in options, false);
  assert.equal(options.mcpServers.reports, connection);
});
