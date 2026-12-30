// Bridges Claude's AskUserQuestion tool to Yak. The SDK offers the tool only when canUseTool is set. In auto mode
// it calls canUseTool only for a step the classifier escalated, so every other tool is denied here and reported
// as held. A session that is not in auto mode (bypass, or a model or account without auto mode) reaches canUseTool
// for every call that needs approval, and allows it as bypass mode would. A question becomes a runner line and
// waits for answer_question or decline_question; every way a wait can end settles the promise.
export const QUESTION_TOOL = 'AskUserQuestion';

export const HELD_MESSAGE = 'Held for the person. Tell them in one or two sentences what you wanted to do and why it was held, call describe_held_step with the held step id, then end your turn.';
export const SUBAGENT_HELD_MESSAGE = 'Held for the person. Stop here: end your work and report to the main agent that a step is held, what you wanted to do and why, with the held step id. The main agent calls describe_held_step with that id and ends its turn.';

// The id names the hold for describe_held_step: Claude never sees the ids of its own tool calls.
export function heldMessage({ toolUseID, agentID } = {}) {
  const text = agentID ? SUBAGENT_HELD_MESSAGE : HELD_MESSAGE;
  return toolUseID ? `${text} (held step id ${toolUseID})` : text;
}
export const NOT_IN_THREADS_MESSAGE = 'This tool is not available here. Go on without it.';
export const NO_QUESTIONS_MESSAGE = 'Ask your question in your reply instead.';

// Claude Code's check on a variable that could be empty names how to write the command safely, so a person is asked
// only when Claude's next try is flagged too. A removal flagged for its target, such as a home directory, is held at once.
const RISKY_REMOVAL = /^Dangerous rm(dir)? operation on possibly-empty variable path\b/;
export const rewriteMessage = (reason) => `Not run: ${reason}. Rewrite the command so that it removes only what you meant to remove, with a literal path or a guarded variable such as "\${DIR:?}", and run it again.`;

export function createQuestionBridge({ write, onHeld = () => {}, onRefused = () => {}, randomUuid = () => crypto.randomUUID() }) {
  const pending = new Map();
  let isAllowingSteps = false;
  // The agents that had their one rewrite in this turn.
  const rewriting = new Set();

  const settle = (id, result, reason) => {
    const entry = pending.get(id);
    if (!entry) return false;
    pending.delete(id);
    entry.signal?.removeEventListener('abort', entry.onAbort);
    write({ type: 'runner', event: 'question_closed', id, reason });
    entry.resolve(result);
    return true;
  };

  const deny = (message) => ({ behavior: 'deny', message });

  const ask = (input, { toolUseID, signal } = {}) => new Promise((resolve) => {
    const id = randomUuid();
    const onAbort = () => settle(id, deny('The turn was interrupted before the person answered.'), 'aborted');
    pending.set(id, { resolve, input, signal, onAbort });
    if (signal?.aborted) { onAbort(); return; }
    signal?.addEventListener('abort', onAbort, { once: true });
    write({ type: 'runner', event: 'question', id, toolUseId: toolUseID ?? null, questions: input?.questions ?? [] });
  });

  return {
    canUseTool(toolName, input, options) {
      if (toolName === QUESTION_TOOL) return ask(input, options);
      if (isAllowingSteps) return Promise.resolve({ behavior: 'allow', updatedInput: input });
      // A tool whose own card is the person's answer (plan mode's exit) always reaches the callback, and no classifier
      // judges it: it is refused without a held step nobody could usefully answer.
      if (options?.requiresUserInteraction === true) {
        onRefused(options.toolUseID);
        return Promise.resolve(deny(NOT_IN_THREADS_MESSAGE));
      }
      const reason = options?.decisionReason ?? '';
      const agent = options?.agentID ?? 'main';
      if (RISKY_REMOVAL.test(reason) && !rewriting.has(agent)) {
        rewriting.add(agent);
        onRefused(options.toolUseID);
        return Promise.resolve(deny(rewriteMessage(reason)));
      }
      onHeld(toolName, input, options);
      return Promise.resolve(deny(heldMessage(options)));
    },
    // True while the session is not in auto mode: no classifier judges a call, so the callback allows it.
    allowSteps(isAllowed) {
      isAllowingSteps = isAllowed;
    },
    endTurn() {
      rewriting.clear();
    },
    // A thread that takes no live questions still passes canUseTool, so escalated steps are never allowed implicitly.
    // AskUserQuestion is in its disallowedTools; the refusal here only covers a CLI that offers it anyway.
    canUseToolWithoutQuestions(toolName, input, options) {
      if (toolName === QUESTION_TOOL) return Promise.resolve(deny(NO_QUESTIONS_MESSAGE));
      return this.canUseTool(toolName, input, options);
    },
    answer({ id, answers }) {
      const entry = pending.get(id);
      if (!entry) return;
      settle(id, { behavior: 'allow', updatedInput: { questions: entry.input.questions, answers: answers ?? {} } }, 'answered');
    },
    decline({ id, message }) {
      settle(id, deny(typeof message === 'string' && message !== '' ? message : 'The person declined to answer.'), 'declined');
    },
    // The turn or the runner is over: nothing will answer these.
    rejectAll(message, reason = 'ended') {
      for (const id of [...pending.keys()]) settle(id, deny(message), reason);
    },
  };
}
