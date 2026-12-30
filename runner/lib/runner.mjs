// Yak SDK runner: JSON lines on stdin, one JSON line per SDK message on stdout.
// stdin:  {type:'start',...} first, then user | interrupt | stop_agent | set_model | set_effort | end | tool_result | answer_question | decline_question.
// stdout: every SDK message unchanged, plus {type:'runner', event} lifecycle lines (and context_usage after each turn and compaction).
import path from 'node:path';
import readline from 'node:readline';
import { randomUUID } from 'node:crypto';
import { sensitiveValues } from './environment.mjs';
import { createRedactor, createSharedSecretsReader } from './redaction.mjs';
import { MANAGED_SETTINGS_FILES, buildOptions, changedSettingsFile, readAutoModeOverride, settingsFileContent, settingsFiles } from './options.mjs';
import { writeOutputStyle } from './output-style.mjs';
import { createYakTools } from './yak-tools.mjs';
import { createConnectionServers } from './connections.mjs';
import { createQuestionBridge } from './questions.mjs';
import { createHoldTracker } from './holds.mjs';
import { createSkillGuard } from './skill-guard.mjs';
import { listProcesses as listSystemProcesses, selectLeftovers } from './process-sweep.mjs';
import { readCgroupMemory, listMemoryUsers, topMemoryUsers, formatMemoryWarning, DEFAULT_WARN_RATIO, REARM_RATIO } from './memory-watchdog.mjs';
import { createSharedFilesWatch, SHARED_FILES_POLL_MS } from './shared-files-watch.mjs';

const SWEEP_DELAY_MS = 60_000;
const KILL_GRACE_MS = 5_000;
const MEMORY_POLL_MS = 5_000;
const STOP_AGENT_TIMEOUT_MS = 15_000;
const BLOCK_INTERRUPT_TIMEOUT_MS = 2_000;
// /proc start times have one-second resolution, so a process started right after the turn began can read slightly early.
const START_TIME_TOLERANCE_MS = 1_000;

export function createRunner({ query, tool, createSdkMcpServer, input, output, exit, environment = process.env,
  listProcesses = listSystemProcesses, kill = process.kill.bind(process), setTimer = setTimeout, clearTimer = clearTimeout, now = Date.now,
  agentUid = process.getuid?.(), readMemory = readCgroupMemory, listMemoryProcesses = listMemoryUsers,
  readSharedSecrets = createSharedSecretsReader(), setPoller = (callback, delay) => setInterval(callback, delay).unref(), clearPoller = clearInterval, newUuid = randomUUID }) {
  const queue = [];
  let wake = null;
  let ended = false;
  let activeQuery = null;
  const redactor = createRedactor([]);
  let hasSecrets = false;
  let turnStartedAtMs = null;
  let sweepTimer = null;
  let killTimer = null;
  // Tasks (agents, workflows, background commands) the CLI reports as running; their processes belong to the session.
  let backgroundTaskCount = 0;
  let backgroundTasks = [];
  // Bash calls of the main agent, and the shells they started in the foreground: only such a shell can be one the CLI
  // moved to the background at its timeout. A shell started with run_in_background, or by a subagent or a workflow, is not.
  const mainShellCalls = new Set();
  const foregroundShells = new Set();
  // The reply's final text came and no result has followed: the sweep is owed once nothing runs in the background.
  let sweepOwed = false;

  const wakeUp = () => { const resolve = wake; wake = null; resolve?.(); };
  // A person can share a key while the runner works, so each line asks for the values that must stay out of the output.
  let ownSecrets = [];
  const renewRedactor = () => {
    const shared = readSharedSecrets();
    if (shared === null) return;
    const secrets = [...ownSecrets, ...shared];
    redactor.setSecrets(secrets);
    hasSecrets = secrets.length > 0;
  };
  const write = (object) => { renewRedactor(); output.write(redactor.redactText(JSON.stringify(object)) + '\n'); };
  const emit = (object) => {
    renewRedactor();
    if (hasSecrets && object.type === 'stream_event') {
      const eventType = object.event?.type;
      if (eventType === 'content_block_delta') { write(redactor.withholdDelta(object)); return; }
      if (eventType === 'content_block_stop') redactor.flushHeld(object, object.event.index).forEach(write);
      else if (eventType === 'message_stop') redactor.flushHeld(object).forEach(write);
    }
    write(object);
  };
  const yak = createYakTools({ write, tool, createSdkMcpServer });
  // yakTools is the list PHP built for this thread: false for a run without a thread, absent from an older PHP.
  const yakServer = (start) => {
    if (start.yakTools === false) return {};
    if (!Array.isArray(start.yakTools)) { runnerLine('yak_tools_missing', { error: 'start has no yakTools list; starting without Yak tools' }); return {}; }
    return { yak: yak.createServer(start.yakTools) };
  };
  let holds = createHoldTracker(write);
  const questions = createQuestionBridge({ write, onHeld: (toolName, input, options) => holds.escalated(toolName, input, options), onRefused: (toolUseId) => holds.excuse(toolUseId) });
  const runnerLine = (event, extra = {}) => emit({ type: 'runner', event, ...extra });
  const describe = (error) => String(error?.stack || error?.message || error);

  // The memory watchdog polls only while a turn runs and warns once per pressure episode.
  let memoryTimer = null;
  let memoryWarned = false;
  let memoryWarnRatio = DEFAULT_WARN_RATIO;

  function checkMemory() {
    try {
      const { usedBytes, limitBytes } = readMemory();
      if (!limitBytes) return;
      const ratio = usedBytes / limitBytes;
      if (ratio < REARM_RATIO) { memoryWarned = false; return; }
      if (memoryWarned || ratio < memoryWarnRatio) return;
      memoryWarned = true;
      const top = topMemoryUsers(listMemoryProcesses());
      const uuid = newUuid();
      queue.push({ type: 'user', message: { role: 'user', content: formatMemoryWarning(usedBytes, limitBytes, top) }, parent_tool_use_id: null, session_id: '', uuid, priority: 'now' });
      wakeUp();
      runnerLine('memory_pressure', { uuid, usedBytes, limitBytes, top: top.map(({ command, count, rssBytes }) => ({ command, count, rssBytes })) });
    } catch { /* the watchdog must never disturb the message loop */ }
  }

  // Names the files Claude saved for the person, however it wrote them, so Yak collects only real changes.
  let sharedFilesTimer = null;
  let changedSharedFiles = () => [];

  function checkSharedFiles() {
    try {
      const names = changedSharedFiles();
      if (names.length > 0) runnerLine('shared_files_changed', { names });
    } catch { /* the watch must never disturb the message loop */ }
  }
  // The memory of a conversation's container belongs to many people, so no session is told about it.
  let isConversation = false;
  const startWatches = () => {
    if (isConversation) return;
    if (memoryTimer === null) memoryTimer = setPoller(checkMemory, MEMORY_POLL_MS);
    if (sharedFilesTimer === null) sharedFilesTimer = setPoller(checkSharedFiles, SHARED_FILES_POLL_MS);
  };
  // A result can come mid-reply, so only idle ends the pressure episode; otherwise a restarted watch warns again.
  const stopMemoryWatch = () => { if (memoryTimer !== null) clearPoller(memoryTimer); memoryTimer = null; };
  // Only idle ends the shared files watch: a background command can still write a file after the reply's result.
  const stopWatches = () => {
    stopMemoryWatch();
    if (sharedFilesTimer !== null) clearPoller(sharedFilesTimer);
    sharedFilesTimer = null;
  };

  const cancelSweep = () => { if (sweepTimer) clearTimer(sweepTimer); sweepTimer = null; };

  // The turn finished but the SDK has not emitted a result: a process the agent left running
  // (for example a test server holding a pipe open) can keep the turn alive, so stop it.
  function sweep() {
    sweepTimer = null;
    stopLeftShells();
    try {
      if (turnStartedAtMs === null || agentUid === undefined || backgroundTaskCount > 0) return;
      const processes = listProcesses();
      // The runner protects itself and, through it, the CLI and every MCP server below it.
      const pids = selectLeftovers(processes, { agentUid, turnStartedAtMs: turnStartedAtMs - START_TIME_TOLERANCE_MS, protectedPids: new Set([process.pid]) });
      if (pids.length === 0) return;
      const commands = pids.map((pid) => processes.find((entry) => entry.pid === pid)?.command ?? '');
      const signal = (targets, name) => targets.forEach((pid) => { try { kill(pid, name); } catch { /* already gone */ } });
      signal(pids, 'SIGTERM');
      const startedAt = new Map(processes.map((entry) => [entry.pid, entry.startedAtMs]));
      killTimer = setTimer(() => {
        killTimer = null;
        try {
          // Only a pid that still has the same start time is the same process, never a recycled pid.
          const survivors = new Set(listProcesses().filter((entry) => startedAt.get(entry.pid) === entry.startedAtMs).map((entry) => entry.pid));
          signal(pids.filter((pid) => survivors.has(pid)), 'SIGKILL');
        } catch { /* the sweep must never disturb the message loop */ }
      }, KILL_GRACE_MS);
      runnerLine('swept', { pids, commands });
    } catch { /* the sweep must never disturb the message loop */ }
  }

  // A shell command the main agent left running after its final answer (one the CLI moved to the background
  // when it ran past its timeout) holds the turn open until the command's time limit, so stop it. Shells started
  // in the background on purpose, agents, workflows, monitors and the shells they started keep running.
  function stopLeftShells() {
    const shells = backgroundTasks.filter((task) => task?.task_type === 'local_bash' && foregroundShells.has(task.task_id));
    if (shells.length === 0 || !activeQuery) return;
    shells.forEach((task) => Promise.resolve().then(() => activeQuery.stopTask(task.task_id)).catch(() => { /* already over */ }));
    runnerLine('shells_stopped', { tasks: shells.map((task) => ({ taskId: task.task_id, description: task.description ?? '' })) });
  }

  function trackTurn(message) {
    if (message.type === 'system' && message.subtype === 'background_tasks_changed') {
      backgroundTasks = Array.isArray(message.tasks) ? message.tasks : [];
      backgroundTaskCount = backgroundTasks.length;
      // The sweep that was skipped for running tasks is armed again when the last one is over.
      if (backgroundTaskCount === 0 && sweepOwed && sweepTimer === null) sweepTimer = setTimer(sweep, SWEEP_DELAY_MS);
      return;
    }
    if (message.type === 'system' && message.subtype === 'task_started') {
      if (message.task_type === 'local_bash' && message.is_backgrounded === false && mainShellCalls.has(message.tool_use_id)) foregroundShells.add(message.task_id);
      return;
    }
    // The CLI reports idle only when the reply and every background task are over, so nothing is left to sweep.
    if (message.type === 'system' && message.subtype === 'session_state_changed' && message.state === 'idle') { cancelSweep(); sweepOwed = false; turnStartedAtMs = null; stopWatches(); memoryWarned = false; return; }
    if (message.type === 'result') { cancelSweep(); sweepOwed = false; stopMemoryWatch(); return; }
    // Subagent messages carry parent_tool_use_id and agent_id; only the main agent's answer ends the turn.
    if (message.type !== 'assistant' || message.parent_tool_use_id || message.agent_id) return;
    // A result can come mid-reply (a priority-now message interrupts the work), and the reply goes on after it.
    startWatches();
    const blocks = Array.isArray(message.message?.content) ? message.message.content : [];
    blocks.forEach((block) => { if (block?.type === 'tool_use' && block.name === 'Bash' && typeof block.id === 'string') mainShellCalls.add(block.id); });
    if (turnStartedAtMs === null && blocks.some((block) => block?.type === 'tool_use')) turnStartedAtMs = now();
    cancelSweep();
    sweepOwed = false;
    // The final answer is a text-only message; the stream reports its stop_reason as null.
    if (blocks.some((block) => block?.type === 'text') && !blocks.some((block) => block?.type === 'tool_use')) {
      sweepOwed = true;
      sweepTimer = setTimer(sweep, SWEEP_DELAY_MS);
    }
  }

  // Decides, just before a queued message reaches the session, whether it may: set by run().
  let mayPrompt = () => true;
  // Rewrites the text of a message that would start a skill Claude may not start: set by run().
  let guardPrompt = (text) => text;

  async function* promptStream() {
    while (true) {
      while (queue.length) {
        const message = queue.shift();
        const { content } = message.message;
        // Only a typed `/name` waits for the check, so any other message reaches the session at once.
        if (typeof content === 'string' && content.trimStart().startsWith('/')) message.message.content = await guardPrompt(content);
        if (mayPrompt(message)) yield message;
      }
      if (ended) return;
      await new Promise((resolve) => { wake = resolve; });
    }
  }

  // Answers every turn with the reason the session cannot run, until the runner ends.
  async function refuseTurns(blocked) {
    while (!ended) {
      while (queue.length) runnerLine('auto_mode_unavailable', { ...blocked, uuid: queue.shift().uuid });
      if (!ended) await new Promise((resolve) => { wake = resolve; });
    }
  }

  async function run(start) {
    ownSecrets = sensitiveValues(environment, start);
    redactor.setSecrets(ownSecrets);
    hasSecrets = ownSecrets.length > 0;
    isConversation = start.conversation === true;
    if (start.toolTimeoutMs > 0) yak.waitUpTo(start.toolTimeoutMs);
    if (start.memoryWarnRatio > 0 && start.memoryWarnRatio <= 1) memoryWarnRatio = start.memoryWarnRatio;
    try {
      writeOutputStyle(start);
    } catch (error) {
      // A style that could not be written would name one Claude Code cannot find, so the thread writes in the default style.
      runnerLine('output_style_failed', { error: describe(error) });
      start = { ...start, outputStyle: null };
    }
    if (typeof start.cwd === 'string' && !isConversation) changedSharedFiles = createSharedFilesWatch(path.join(start.cwd, '.yak-artifacts/shared'));
    holds = createHoldTracker(write);
    // A run in auto mode holds every escalated step; a run in another mode (one without a person) passes the
    // callback only for questions, and allows every other call as bypass mode does.
    const isAutoMode = (start.permissionMode || 'auto') === 'auto';
    questions.allowSteps(!isAutoMode);
    const canUseTool = isAutoMode || start.askUserQuestion ? (start.askUserQuestion ? questions.canUseTool : questions.canUseToolWithoutQuestions).bind(questions) : undefined;
    // A repository's own settings can turn auto mode off, and its allow rules would then let calls run that nothing
    // judges. Such a session never starts, and stops when the agent writes such a setting or the session leaves auto
    // mode: no later turn reaches the model, and each one is answered with the reason.
    const repositoryLine = ({ file, setting }) => ({ permissionMode: null, reason: 'repository_settings', file, setting, blocked: true });
    let blocked = null;
    const block = (line) => {
      if (blocked) return;
      blocked = line;
      runnerLine('auto_mode_unavailable', line);
      questions.rejectAll('The session stopped: auto mode is off.', 'aborted');
      // Close whatever interrupt() does: a session that never answers it still ends.
      const closing = activeQuery;
      let timer = null;
      const timedOut = new Promise((resolve) => { timer = setTimer(resolve, BLOCK_INTERRUPT_TIMEOUT_MS); });
      Promise.race([Promise.resolve(closing?.interrupt()).catch(() => {}), timedOut]).finally(() => { clearTimer(timer); closing?.close?.(); });
    };
    // The settings files must stay as the host recorded them before any agent ran. A difference stops the session for
    // good (Yak keeps it stopped after a restart, even once the file is back): before each turn, and in hooks before and
    // after every tool call and when the agent stops, so a setting written mid-turn never takes effect unseen.
    const baseline = start.settingsBaseline;
    // The line carries what the file holds now and, from the hook after a tool call, the step that changed it.
    const changedLine = (file, setting, toolUseId = null) => ({ ...repositoryLine({ file, setting }), settingsChanged: true, ...settingsFileContent(file), toolUseId });
    const checkSettings = (toolUseId = null) => {
      if (blocked || !isAutoMode) return;
      const changed = changedSettingsFile(start, baseline);
      if (changed) block(changedLine(changed, 'changed during the session', toolUseId));
    };
    const skills = createSkillGuard(start);
    if (isAutoMode) guardPrompt = skills.guardPrompt;
    const deny = (hookEventName, permissionDecisionReason) => ({ hookSpecificOutput: { hookEventName, permissionDecision: 'deny', permissionDecisionReason } });
    const preToolUse = async (input) => {
      checkSettings();
      if (blocked) return deny('PreToolUse', 'Auto mode is off for this session. Stop here.');
      const refusal = await skills.refusalOf(input?.tool_name, input?.tool_input);
      if (refusal === null) return {};
      // No person can allow it, so it is a refused call and not a held step.
      holds.excuse(input?.tool_use_id);
      return deny('PreToolUse', refusal);
    };
    const preSkillShell = async (input) => (await skills.mayRunShell(input?.command_name ?? '') ? {} : deny('PreSkillShellCommand', 'This skill is not the version on the default branch, so its commands do not run while it loads.'));
    const afterToolUse = async (input, toolUseID) => { checkSettings(input?.tool_use_id ?? toolUseID ?? null); return {}; };
    // Claude Code read a changed settings file: the session may use it from here on, even when the file is put back
    // before the next check. Changed skills are judged when they start.
    const settingsPaths = { user_settings: 'user', project_settings: 'project', local_settings: 'local' };
    const configChange = async (input) => {
      if (input?.source === 'skills') return {};
      const source = settingsPaths[input?.source];
      const file = input?.file_path ?? (source ? settingsFiles({ ...start, settingSources: [source] })[0] : MANAGED_SETTINGS_FILES[0]);
      block(changedLine(file, 'changed during the session'));
      return { decision: 'block', reason: 'Claude settings may not change during a session.' };
    };
    let startBlock = null;
    if (isAutoMode) {
      const changed = baseline && typeof baseline === 'object' ? changedSettingsFile(start, baseline) : null;
      const override = readAutoModeOverride(start);
      if (!baseline || typeof baseline !== 'object') startBlock = repositoryLine({ file: null, setting: 'no settings baseline' });
      else if (start.settingsChanged === true) startBlock = changedLine(changed, 'changed during the session');
      // The baseline is the default branch's file: a checkout whose file differs runs on settings nobody reviewed there.
      else if (changed) startBlock = changedLine(changed, 'differs from the default branch');
      else if (override) startBlock = repositoryLine(override);
    }
    if (startBlock) {
      blocked = startBlock;
      runnerLine('auto_mode_unavailable', blocked);
      runnerLine('started', { pid: process.pid, holdsSteps: isAutoMode });
      await refuseTurns(blocked);
      stopWatches();
      runnerLine('done');
      return;
    }
    mayPrompt = (message) => {
      checkSettings();
      if (!blocked) return true;
      runnerLine('auto_mode_unavailable', { ...blocked, uuid: message.uuid });
      return false;
    };
    // A session that reports another mode has no classifier judging its calls. Its steps stay held, unless Yak said
    // at start that the model is known to lack auto mode, and Yak is told once per change. A session that was in auto
    // mode and leaves it stops.
    let isAutoModeOff = false;
    let wasAutoMode = false;
    const followPermissionMode = (message) => {
      if (!isAutoMode || message.type !== 'system' || (message.subtype !== 'init' && message.subtype !== 'status') || typeof message.permissionMode !== 'string') return;
      // Plan mode is a mode the agent enters for a while, not a session without auto mode.
      if (message.permissionMode === 'plan') return;
      if (message.permissionMode === 'auto') wasAutoMode = true;
      else if (wasAutoMode) { block({ permissionMode: message.permissionMode, reason: 'session_mode', blocked: true }); return; }
      const isOff = message.permissionMode !== 'auto';
      if (isOff === isAutoModeOff) return;
      isAutoModeOff = isOff;
      questions.allowSteps(isOff && start.allowStepsWithoutAutoMode === true);
      if (isOff) runnerLine('auto_mode_unavailable', { permissionMode: message.permissionMode, reason: 'session_mode' });
    };
    activeQuery = query({ prompt: promptStream(), options: buildOptions(start, environment, { ...createConnectionServers({ connections: start.connections, call: yak.call }), ...yakServer(start) }, canUseTool, isAutoMode ? { PreToolUse: [{ hooks: [preToolUse], onFailure: 'block' }], PreSkillShellCommand: [{ hooks: [preSkillShell], onFailure: 'block' }], PostToolUse: [{ hooks: [afterToolUse] }], Stop: [{ hooks: [afterToolUse] }], ConfigChange: [{ hooks: [configChange], onFailure: 'block' }] } : undefined) });
    runnerLine('started', { pid: process.pid, holdsSteps: isAutoMode });
    let sawResult = false;
    try {
      for await (const message of activeQuery) {
        if (message.type === 'result') sawResult = true;
        trackTurn(message);
        holds.track(message);
        if (message.type === 'system' && message.subtype === 'permission_denied') holds.denied(message);
        if (message.type === 'result') { holds.reconcile(message); questions.endTurn(); }
        followPermissionMode(message);
        emit(message);
        if (message.type === 'system' && message.subtype === 'init') reportCommands(message);
        if (message.type === 'result' || (message.type === 'system' && message.subtype === 'compact_boundary')) reportContextUsage();
      }
    } catch (error) {
      // The CLI exits 1 after an error result; the result line already carried the outcome. A session this runner
      // closed ends however the SDK reports it.
      if (!sawResult && !blocked) throw error;
      if (!blocked) runnerLine('exit_after_result', { error: describe(error) });
    }
    if (blocked) await refuseTurns(blocked);
    stopWatches();
    runnerLine('done');
  }

  // The init line names the slash commands; only the control channel knows their descriptions, so ask once per session.
  function reportCommands(init) {
    Promise.resolve(activeQuery.supportedCommands?.())
      .then((commands) => {
        if (!Array.isArray(commands)) return;
        runnerLine('commands', {
          commands: commands.map(({ name, description, argumentHint, builtin }) => ({ name, description: description ?? '', argumentHint: argumentHint || null, builtin: builtin === true })),
          skills: init.skills ?? [],
          terminal: init.terminal_slash_commands ?? [],
        });
      })
      .catch((error) => runnerLine('commands_failed', { error: describe(error) }));
  }

  // Claude Code knows when it compacts on its own; Yak shows that threshold, so ask after each turn and each compaction.
  function reportContextUsage() {
    Promise.resolve(activeQuery.getContextUsage?.({ detail: 'summary' }))
      .then((usage) => {
        if (!usage) return;
        runnerLine('context_usage', {
          model: usage.model ?? null,
          totalTokens: usage.totalTokens ?? null,
          maxTokens: usage.maxTokens ?? null,
          autoCompactThreshold: usage.autoCompactThreshold ?? null,
          isAutoCompactEnabled: usage.isAutoCompactEnabled === true,
        });
      })
      .catch((error) => runnerLine('context_usage_failed', { error: describe(error) }));
  }

  // Stops one agent or workflow and answers with a runner line, so Yak never waits on a silent runner.
  function stopAgent(taskId) {
    if (typeof taskId !== 'string' || taskId === '') { runnerLine('agent_stop_failed', { taskId: null, error: 'stop_agent requires taskId' }); return; }
    if (!activeQuery) { runnerLine('agent_stop_failed', { taskId, error: 'no active session' }); return; }
    let timer = null;
    const timedOut = new Promise((_, reject) => { timer = setTimer(() => reject(new Error('stopTask timed out')), STOP_AGENT_TIMEOUT_MS); });
    Promise.race([activeQuery.stopTask(taskId), timedOut])
      .then(() => runnerLine('agent_stopped', { taskId }), (error) => runnerLine('agent_stop_failed', { taskId, error: describe(error) }))
      .finally(() => clearTimer(timer));
  }

  function handle(command) {
    if (command.type === 'user') {
      if (!command.uuid) { runnerLine('bad_line', { error: 'user line requires uuid' }); return; }
      turnStartedAtMs = null;
      cancelSweep();
      sweepOwed = false;
      startWatches();
      queue.push({
        type: 'user',
        message: { role: 'user', content: command.text },
        parent_tool_use_id: null,
        session_id: '',
        uuid: command.uuid,
        ...(command.priority ? { priority: command.priority } : {}),
      });
      wakeUp();
    } else if (command.type === 'interrupt') {
      questions.rejectAll('The turn was interrupted before the person answered.', 'aborted');
      activeQuery?.interrupt().then(() => runnerLine('interrupted'));
    } else if (command.type === 'stop_agent') {
      stopAgent(command.taskId);
    } else if (command.type === 'set_model') {
      activeQuery?.setModel(command.model).catch((error) => runnerLine('error', { error: describe(error) }));
    } else if (command.type === 'set_effort') {
      activeQuery?.applyFlagSettings({ effortLevel: command.effort ?? null }).catch((error) => runnerLine('error', { error: describe(error) }));
    } else if (command.type === 'answer_question') {
      questions.answer(command);
    } else if (command.type === 'decline_question') {
      questions.decline(command);
    } else if (command.type === 'tool_result') {
      yak.resolveToolResult(command);
    } else if (command.type === 'end') {
      ended = true;
      yak.rejectAll('The runner ended before Yak answered');
      questions.rejectAll('The runner ended before the person answered.');
      wakeUp();
    }
  }

  let started = false;
  const lines = readline.createInterface({ input });
  lines.on('line', (line) => {
    if (!line.trim()) return;
    let command;
    try { command = JSON.parse(line); } catch { runnerLine('bad_line', { length: line.length }); return; }
    if (!started) {
      // `start_auto` starts a thread in auto mode. A runner from before held steps knows only `start` and exits here, so it
      // never runs a turn that needs them.
      if (command.type !== 'start' && command.type !== 'start_auto') { runnerLine('error', { error: 'first line must be start' }); exit(2); return; }
      if (typeof command.placeholder !== 'string' || typeof command.anthropicBaseUrl !== 'string') { runnerLine('error', { error: 'start requires placeholder and anthropicBaseUrl' }); exit(2); return; }
      started = true;
      run(command).then(() => exit(0), (error) => { runnerLine('error', { error: describe(error) }); exit(1); });
      return;
    }
    handle(command);
  });
  lines.on('close', () => { ended = true; yak.rejectAll('The runner ended before Yak answered'); questions.rejectAll('The runner ended before the person answered.'); wakeUp(); });

  return {
    shutdown() {
      cancelSweep();
      stopWatches();
      if (killTimer) clearTimer(killTimer);
      ended = true;
      yak.rejectAll('The runner shut down before Yak answered');
      questions.rejectAll('The runner shut down before the person answered.');
      wakeUp();
      return Promise.resolve(activeQuery?.interrupt()).catch(() => {});
    },
  };
}
