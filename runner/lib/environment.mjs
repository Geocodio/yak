const PASSTHROUGH_VARIABLES = ['PATH', 'LANG', 'LC_ALL', 'TERM', 'TMPDIR', 'SHELL', 'USER', 'LOGNAME', 'GH_TOKEN'];
// Passthrough variables whose values must never reach the output. The agent can read these
// (it needs GH_TOKEN for git and gh), so redaction is defence in depth only.
const SENSITIVE_PASSTHROUGH_VARIABLES = ['GH_TOKEN'];
export const BASH_SETUP_FILE = '/opt/yak-runner/hooks/bash-setup.sh';
const STREAM_IDLE_TIMEOUT_MS = '1800000';
// Names an operator can never forward, because the runner sets them itself or they carry
// Anthropic credentials the sandbox must not hold.
const RESERVED_PREFIXES = ['ANTHROPIC_', 'CLAUDE_'];
const RESERVED_NAMES = ['HOME', 'PATH'];

// The operator's extra variables (Ansible `agent_extra_env`), named in the start command.
// Their values are already in the runner's environment through the sandbox container config.
export function passthroughNames(start) {
  const names = Array.isArray(start.passthroughEnv) ? start.passthroughEnv : [];
  return names.filter((name) => typeof name === 'string'
    && /^[A-Z_][A-Z0-9_]*$/.test(name)
    && !RESERVED_NAMES.includes(name)
    && !RESERVED_PREFIXES.some((prefix) => name.startsWith(prefix)));
}

// The SDK replaces the child environment with options.env, so this is the whole environment
// the agent sees. The CLI authenticates with the thread's placeholder against the host's auth
// proxy, which swaps in the real credential. No real credential exists inside the sandbox.
export function buildChildEnvironment(start, processEnvironment) {
  if (start.conversation) return conversationEnvironment(start, processEnvironment);
  const environment = {};
  for (const name of [...PASSTHROUGH_VARIABLES, ...passthroughNames(start)]) {
    if (processEnvironment[name] !== undefined) environment[name] = processEnvironment[name];
  }
  environment.HOME = '/home/yak';
  environment.CLAUDE_CONFIG_DIR = start.claudeConfigDir;
  environment.CLAUDE_STREAM_IDLE_TIMEOUT_MS = STREAM_IDLE_TIMEOUT_MS;
  environment.CLAUDE_BYTE_STREAM_IDLE_TIMEOUT_MS = STREAM_IDLE_TIMEOUT_MS;
  environment.ANTHROPIC_BASE_URL = start.anthropicBaseUrl;
  environment.CLAUDE_CODE_OAUTH_TOKEN = start.placeholder;
  // Claude Code hands hooks no credential; the sandbox plugin bundle maps this to ANTHROPIC_AUTH_TOKEN in hook commands only.
  // ANTHROPIC_AUTH_TOKEN itself would outrank the claude.ai login and end the usage events the app reads.
  environment.YAK_PLUGIN_AUTH_TOKEN = start.placeholder;
  environment.CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC = '1';
  // The CLI runs this file in the shell of each Bash command, before the command. A hook must not change the command
  // itself: auto mode reviews it as Claude wrote it, and holds one that is different when it runs.
  environment.CLAUDE_ENV_FILE = BASH_SETUP_FILE;
  if (start.subagents) {
    // Background agents and tasks run past Claude's reply; the CLI reports the true end of the session as session_state_changed idle.
    environment.CLAUDE_CODE_EMIT_SESSION_STATE_EVENTS = '1';
  } else {
    // Documented in the SDK's backgroundTasks(): with this set nothing is backgrounded, so a timed-out command cannot keep a finished turn open.
    environment.CLAUDE_CODE_DISABLE_BACKGROUND_TASKS = '1';
  }
  return environment;
}

// A conversation shares its container with those of other people, so it gets no operator variable and no GitHub token,
// and its home is its own directory. Memory is off because the conversation keeps only what Yak sends it.
function conversationEnvironment(start, processEnvironment) {
  const environment = {};
  for (const name of ['PATH', 'LANG', 'LC_ALL']) {
    if (processEnvironment[name] !== undefined) environment[name] = processEnvironment[name];
  }
  return {
    ...environment,
    HOME: start.cwd,
    CLAUDE_CONFIG_DIR: start.claudeConfigDir,
    CLAUDE_STREAM_IDLE_TIMEOUT_MS: STREAM_IDLE_TIMEOUT_MS,
    CLAUDE_BYTE_STREAM_IDLE_TIMEOUT_MS: STREAM_IDLE_TIMEOUT_MS,
    ANTHROPIC_BASE_URL: start.anthropicBaseUrl,
    CLAUDE_CODE_OAUTH_TOKEN: start.placeholder,
    CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: '1',
    CLAUDE_CODE_DISABLE_ATTACHMENTS: '1',
    CLAUDE_CODE_DISABLE_AUTO_MEMORY: '1',
    CLAUDE_CODE_DISABLE_BACKGROUND_TASKS: '1',
    // Without built-in tools there is no tool search, so every tool is offered at the start.
    ENABLE_TOOL_SEARCH: 'false',
  };
}

export function sensitiveValues(processEnvironment, start = {}) {
  const values = [...SENSITIVE_PASSTHROUGH_VARIABLES, ...passthroughNames(start)].map((name) => processEnvironment[name]);
  return values.filter((value) => typeof value === 'string' && value !== '');
}
