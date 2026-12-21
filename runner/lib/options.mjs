import { readFileSync } from 'node:fs';
import { buildChildEnvironment } from './environment.mjs';

// Wakeup and cron tools would outlive the sandbox turn, so the agent never gets them.
export const DEFAULT_DISALLOWED_TOOLS = ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList'];

export const ENVIRONMENT_NOTE_HOOK_COMMAND = 'node /opt/yak-runner/hooks/environment-note.mjs';

// The CLI hands each Bash command a stdin that never sends anything and never closes, so a program that waits for
// input (an interactive shell, a prompt) hangs until its time limit. With /dev/null it reads end of input and goes on.
// `exec` changes only the stdin of the shell that runs this one command, so redirections inside the command, heredocs
// and pipes still read what they name, and nothing has to close after the command.
export function withoutStdin(command) {
  if (typeof command !== 'string' || command.trim() === '') return command;
  return `exec < /dev/null\n${command}`;
}

const stdinHook = async (input) => {
  const command = input?.tool_input?.command;
  const wrapped = withoutStdin(command);
  if (wrapped === command) return {};
  return { hookSpecificOutput: { hookEventName: 'PreToolUse', updatedInput: { ...input.tool_input, command: wrapped } } };
};

// canUseTool is what makes the SDK offer AskUserQuestion; without it the tool does not exist for the agent.
export function buildOptions(start, environment, extraMcpServers = {}, canUseTool = undefined) {
  const options = {
    cwd: start.cwd || '/workspace',
    model: start.model,
    permissionMode: start.permissionMode || 'bypassPermissions',
    env: buildChildEnvironment(start, environment),
    includePartialMessages: !!start.partial,
    settingSources: start.settingSources || ['user', 'project', 'local'],
    disallowedTools: [...new Set([...DEFAULT_DISALLOWED_TOOLS, ...(start.disallowedTools ?? [])])],
    settings: buildSettings(start),
    hooks: { PreToolUse: [{ matcher: 'Bash', hooks: [stdinHook] }] },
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

// The hook goes in through options.settings, not a file in the config directory, because that directory is synced to the session store.
function buildSettings(start) {
  const caller = start.settings ?? {};
  const hook = {
    matcher: 'resume',
    hooks: [{ type: 'command', command: start.environmentNoteHookCommand || ENVIRONMENT_NOTE_HOOK_COMMAND }],
  };
  // The writing style of the person who started the thread; without one Claude Code writes in its default style.
  const outputStyle = typeof start.outputStyle?.name === 'string' ? { outputStyle: start.outputStyle.name } : {};
  // Commits and pull requests carry no SDK attribution text.
  return { attribution: { commit: '', pr: '', sessionUrl: false }, ...outputStyle, ...caller, hooks: { ...caller.hooks, SessionStart: [hook, ...(caller.hooks?.SessionStart ?? [])] } };
}
