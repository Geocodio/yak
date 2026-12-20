// Bridges Claude's AskUserQuestion tool to Yak. The SDK offers the tool only when canUseTool is set. In auto mode
// it calls canUseTool only for a step the classifier escalated, so every other tool is denied here and reported
// as held; it is never allowed implicitly. A question becomes a runner line and
// waits for answer_question or decline_question; every way a wait can end settles the promise.
export const QUESTION_TOOL = 'AskUserQuestion';

export const HELD_MESSAGE = 'Held for the person. Tell them in one or two sentences what you wanted to do and why it was held, call describe_held_step, then end your turn.';
export const NO_QUESTIONS_MESSAGE = 'Ask your question in your reply instead.';

export function createQuestionBridge({ write, onHeld = () => {}, randomUuid = () => crypto.randomUUID() }) {
  const pending = new Map();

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
      if (toolName !== QUESTION_TOOL) {
        onHeld(toolName, input, options);
        return Promise.resolve(deny(HELD_MESSAGE));
      }
      return ask(input, options);
    },
    // A thread that takes no live questions still passes canUseTool, so escalated steps are never allowed implicitly.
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
