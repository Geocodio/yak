import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { buildChildEnvironment } from './environment.mjs';
import { skillsDirectoryPluginsOff } from './skill-guard.mjs';

// Wakeup and cron tools would outlive the sandbox turn, so the agent never gets them.
export const DEFAULT_DISALLOWED_TOOLS = ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList'];

export const ENVIRONMENT_NOTE_HOOK_COMMAND = 'node /opt/yak-runner/hooks/environment-note.mjs';

// The CLI hands each Bash command a stdin that never sends anything and never closes, so a program that waits for
// input (an interactive shell, a prompt) hangs until its time limit. With /dev/null it reads end of input and goes on.
// `exec` changes only the stdin of the shell that runs this one command, so redirections inside the command, heredocs
// and pipes still read what they name, and nothing has to close after the command.
const STDIN_LINE = 'exec < /dev/null\n';
export function withoutStdin(command) {
  if (typeof command !== 'string' || command.trim() === '') return command;
  return `${STDIN_LINE}${command}`;
}

// A tool input as Claude wrote it: a person who judges a held step reads the command without the line added here.
export function asWritten(input) {
  return typeof input?.command === 'string' && input.command.startsWith(STDIN_LINE) ? { ...input, command: input.command.slice(STDIN_LINE.length) } : input;
}

const stdinHook = async (input) => {
  const command = input?.tool_input?.command;
  const wrapped = withoutStdin(command);
  if (wrapped === command) return {};
  return { hookSpecificOutput: { hookEventName: 'PreToolUse', updatedInput: { ...input.tool_input, command: wrapped } } };
};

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
    hooks: { ...hooks, PreToolUse: [...(hooks?.PreToolUse ?? []), { matcher: 'Bash', hooks: [stdinHook] }] },
  };
  if (start.effort) options.effort = start.effort;
  if (canUseTool) options.canUseTool = canUseTool;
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

// The Claude settings files a session reads: the user's in the config directory, the checkout's project and local ones.
// Claude Code also reads the managed settings on this path. They rank above every other settings file and no sandbox has
// them, so one that appears was written by the session. The directory counts as a file: once it exists it reads as unreadable.
export const MANAGED_SETTINGS_FILES = ['/etc/claude-code/managed-settings.json', '/etc/claude-code/managed-settings.d'];

export function settingsFiles(start) {
  const sources = start.settingSources || ['user', 'project', 'local'];
  const cwd = start.cwd || '/workspace';
  return [...[
    ['user', path.join(start.claudeConfigDir || '/home/yak/.claude', 'settings.json')],
    ['project', path.join(cwd, '.claude', 'settings.json')],
    ['local', path.join(cwd, '.claude', 'settings.local.json')],
  ].filter(([source]) => sources.includes(source)).map(([, file]) => file), ...MANAGED_SETTINGS_FILES];
}

// The settings file that turns auto mode off, with the setting that does it, or null. The host's settings cannot take back
// a `disableAutoMode` (the setting only knows 'disable'), so the runner looks itself. Another default mode does not count:
// the flag settings pin auto over it, the init line is checked, and one the agent writes is a change to the file.
export function readAutoModeOverride(start, read = (file) => readFileSync(file, 'utf8')) {
  for (const file of settingsFiles(start)) {
    let settings;
    // Fail closed: only a missing file is no override. One this runner cannot read or parse may still be read by
    // Claude Code (comments, another parser), so it blocks the session.
    try {
      settings = JSON.parse(read(file).replace(/^\uFEFF/, ''));
    } catch (error) {
      if (error?.code === 'ENOENT') continue;
      return { file, setting: 'unreadable settings' };
    }
    if (settings?.disableAutoMode !== undefined) return { file, setting: 'disableAutoMode' };
    if (settings?.permissions?.disableAutoMode !== undefined) return { file, setting: 'permissions.disableAutoMode' };
  }
  return null;
}

// The settings files as they are now: each file's sha256, 'absent', or 'unreadable'. The host records the same before
// any agent runs, as the session's baseline.
export function snapshotSettingsFiles(start, read = (file) => readFileSync(file)) {
  return Object.fromEntries(settingsFiles(start).map((file) => {
    let state;
    try {
      state = createHash('sha256').update(read(file)).digest('hex');
    } catch (error) {
      state = error?.code === 'ENOENT' ? 'absent' : 'unreadable';
    }
    return [file, state];
  }));
}

// The first settings file that is not as the baseline recorded it, or null. Any change counts: an allow rule, a hook
// or an extra directory the agent writes would widen what the session may do. A file the baseline lacks counts too. A
// file with a list in the baseline may be as any entry of it.
export function changedSettingsFile(start, baseline, read) {
  const now = snapshotSettingsFiles(start, read);
  return Object.keys(now).find((file) => ![].concat(baseline[file] ?? []).includes(now[file])) ?? null;
}

// What a changed settings file holds now, for the person who decides on it: its text up to 64 KB, or that it is absent,
// unreadable or too large to show.
export const SETTINGS_CONTENT_LIMIT = 64 * 1024;
export function settingsFileContent(file, read = (path) => readFileSync(path)) {
  if (!file) return { content: null, isAbsent: false, isTooLarge: false };
  let bytes;
  try {
    bytes = read(file);
  } catch (error) {
    return { content: null, isAbsent: error?.code === 'ENOENT', isTooLarge: false };
  }
  const buffer = Buffer.isBuffer(bytes) ? bytes : Buffer.from(String(bytes));
  if (buffer.length > SETTINGS_CONTENT_LIMIT) return { content: null, isAbsent: false, isTooLarge: true };
  // Bytes that are not UTF-8 read as unreadable: decoded text would show, and hash as, a file other than the one on disk.
  try {
    return { content: new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(buffer), isAbsent: false, isTooLarge: false };
  } catch {
    return { content: null, isAbsent: false, isTooLarge: false };
  }
}

// The hook goes in through options.settings, not a file in the config directory, because that directory is synced to the session store.
// An auto mode run also pins the default mode, and the hooks the settings checks run in, in these flag settings, which
// rank above the checkout's own, and keeps
// the agent from editing the checkout's settings files, which could turn auto mode off.
export const SETTINGS_FILE_DENY_RULES = ['Edit(./.claude/settings.json)', 'Edit(./.claude/settings.local.json)'];
function buildSettings(start) {
  const caller = start.settings ?? {};
  const pinned = (start.permissionMode || 'auto') === 'auto'
    ? { disableAllHooks: false, enabledPlugins: { ...caller.enabledPlugins, ...skillsDirectoryPluginsOff(start) }, permissions: { ...caller.permissions, defaultMode: 'auto', deny: [...new Set([...(caller.permissions?.deny ?? []), ...SETTINGS_FILE_DENY_RULES])] } }
    : {};
  const hook = {
    matcher: 'resume',
    hooks: [{ type: 'command', command: start.environmentNoteHookCommand || ENVIRONMENT_NOTE_HOOK_COMMAND }],
  };
  // The writing style of the person who started the thread; without one Claude Code writes in its default style.
  const outputStyle = typeof start.outputStyle?.name === 'string' ? { outputStyle: start.outputStyle.name } : {};
  // Commits and pull requests carry no SDK attribution text.
  return { attribution: { commit: '', pr: '', sessionUrl: false }, ...outputStyle, ...caller, ...pinned, hooks: { ...caller.hooks, SessionStart: [hook, ...(caller.hooks?.SessionStart ?? [])] } };
}
