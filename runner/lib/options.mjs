import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { buildChildEnvironment } from './environment.mjs';

// Wakeup and cron tools would outlive the sandbox turn, so the agent never gets them.
export const DEFAULT_DISALLOWED_TOOLS = ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList'];

export const ENVIRONMENT_NOTE_HOOK_COMMAND = 'node /opt/yak-runner/hooks/environment-note.mjs';

// canUseTool is what makes the SDK offer AskUserQuestion; without it the tool does not exist for the agent.
export function buildOptions(start, environment, extraMcpServers = {}, canUseTool = undefined, hooks = undefined) {
  const options = {
    cwd: start.cwd || '/workspace',
    model: start.model,
    permissionMode: start.permissionMode || 'auto',
    env: buildChildEnvironment(start, environment),
    includePartialMessages: !!start.partial,
    settingSources: start.settingSources || ['user', 'project', 'local'],
    // Without live questions the tool is not offered at all, rather than offered and refused.
    disallowedTools: [...new Set([...DEFAULT_DISALLOWED_TOOLS, ...(start.disallowedTools ?? []), ...(start.askUserQuestion ? [] : ['AskUserQuestion'])])],
    settings: buildSettings(start),
  };
  if (start.effort) options.effort = start.effort;
  if (canUseTool) options.canUseTool = canUseTool;
  if (hooks) options.hooks = hooks;
  if (start.subagents) {
    // A stop of Claude's reply spares background agents; each one stops through stopTask.
    options.perTaskStopAffordance = true;
    options.forwardSubagentText = true;
    options.agentProgressSummaries = true;
    // Undocumented in the SDK typings, so Yak can turn it off if a CLI update removes it.
    if (start.forwardNestedSubagentToolCalls) options.forwardNestedSubagentToolCalls = true;
  }
  if (start.agents) options.agents = start.agents;
  if (Array.isArray(start.plugins) && start.plugins.length > 0) options.plugins = start.plugins;
  if (options.permissionMode === 'bypassPermissions') options.allowDangerouslySkipPermissions = true;
  // `snapshot: false` makes a resumed session render the system prompt again instead of replaying the one it
  // recorded first: for a thread teleported from a computer that is the local prompt, without Yak's rules, and for
  // any thread it is the instructions of the earlier start. Yak's current instructions reach every request. A start
  // without an append still sets the preset, so the session carries no append from an earlier start.
  options.systemPrompt = { type: 'preset', preset: 'claude_code', snapshot: false };
  if (start.appendSystemPrompt) options.systemPrompt.append = start.appendSystemPrompt;
  if (start.resume) options.resume = start.resume;
  // The MCP servers may hold secrets, so the start line carries only the path of a file in the sandbox.
  const fileServers = start.mcpConfigPath ? JSON.parse(readFileSync(start.mcpConfigPath, 'utf8')).mcpServers ?? {} : {};
  const mcpServers = { ...(start.mcpServers ?? {}), ...fileServers, ...extraMcpServers };
  if (Object.keys(mcpServers).length) options.mcpServers = mcpServers;
  if (start.additionalDirectories) options.additionalDirectories = start.additionalDirectories;
  return options;
}

// The checkout's project or local settings file that turns auto mode off or sets another default mode, with the setting
// that does it, or null. The host's settings cannot take back a `disableAutoMode` (the setting only knows 'disable'), so
// the runner looks itself.
export function readAutoModeOverride(start, read = (file) => readFileSync(file, 'utf8')) {
  const sources = start.settingSources || ['user', 'project', 'local'];
  const files = [['project', 'settings.json'], ['local', 'settings.local.json']].filter(([source]) => sources.includes(source));
  for (const [, name] of files) {
    const file = path.join(start.cwd || '/workspace', '.claude', name);
    let settings;
    // Fail closed: only a missing file is no override. One this runner cannot read or parse may still be read by
    // Claude Code (comments, another parser), so it blocks the session.
    try {
      settings = JSON.parse(read(file).replace(/^\uFEFF/, ''));
    } catch (error) {
      if (error?.code === 'ENOENT') continue;
      return { file, setting: 'unreadable settings' };
    }
    const defaultMode = settings?.permissions?.defaultMode;
    if (settings?.disableAutoMode !== undefined) return { file, setting: 'disableAutoMode' };
    if (settings?.permissions?.disableAutoMode !== undefined) return { file, setting: 'permissions.disableAutoMode' };
    if (defaultMode !== undefined && defaultMode !== 'auto') return { file, setting: 'permissions.defaultMode' };
  }
  return null;
}

// The checkout's project and local settings files as the session starts: each file's sha256, or 'absent'.
export function snapshotSettingsFiles(start, read = (file) => readFileSync(file)) {
  const sources = start.settingSources || ['user', 'project', 'local'];
  const files = [['project', 'settings.json'], ['local', 'settings.local.json']].filter(([source]) => sources.includes(source));
  return Object.fromEntries(files.map(([, name]) => {
    const file = path.join(start.cwd || '/workspace', '.claude', name);
    let state;
    try {
      state = createHash('sha256').update(read(file)).digest('hex');
    } catch (error) {
      state = error?.code === 'ENOENT' ? 'absent' : 'unreadable';
    }
    return [file, state];
  }));
}

// The first settings file that is no longer as it was when the session started, or null. Any change counts: an allow
// rule, a hook or an extra directory the agent writes would widen what the session may do.
export function changedSettingsFile(start, snapshot, read) {
  const now = snapshotSettingsFiles(start, read);
  return Object.keys(snapshot).find((file) => now[file] !== snapshot[file]) ?? null;
}

// The hook goes in through options.settings, not a file in the config directory, because that directory is synced to the session store.
// An auto mode run also pins the default mode in these flag settings, which rank above the checkout's own, and keeps
// the agent from editing the checkout's settings files, which could turn auto mode off.
export const SETTINGS_FILE_DENY_RULES = ['Edit(./.claude/settings.json)', 'Edit(./.claude/settings.local.json)'];
function buildSettings(start) {
  const caller = start.settings ?? {};
  const pinned = (start.permissionMode || 'auto') === 'auto'
    ? { permissions: { ...caller.permissions, defaultMode: 'auto', deny: [...new Set([...(caller.permissions?.deny ?? []), ...SETTINGS_FILE_DENY_RULES])] } }
    : {};
  const hook = {
    matcher: 'resume',
    hooks: [{ type: 'command', command: start.environmentNoteHookCommand || ENVIRONMENT_NOTE_HOOK_COMMAND }],
  };
  // Commits and pull requests carry no SDK attribution text.
  return { attribution: { commit: '', pr: '', sessionUrl: false }, ...caller, ...pinned, hooks: { ...caller.hooks, SessionStart: [hook, ...(caller.hooks?.SessionStart ?? [])] } };
}
