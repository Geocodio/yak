import { z } from 'zod';

export const TOOL_CALL_TIMEOUT_MS = 120000;

// In-process MCP server. Each tool call becomes a yak.tool_call line on stdout and waits for the
// matching tool_result command on stdin; an unanswered call resolves to an error after timeoutMs.
export function createYakTools({ write, timeoutMs = TOOL_CALL_TIMEOUT_MS, randomUuid = () => crypto.randomUUID(), tool, createSdkMcpServer }) {
  const pending = new Map();
  let limitMs = timeoutMs;

  const textResult = (text, isError) => ({ content: [{ type: 'text', text }], ...(isError ? { isError: true } : {}) });

  const call = (name, input) => new Promise((resolve) => {
    const callId = randomUuid();
    const timer = setTimeout(() => {
      pending.delete(callId);
      resolve(textResult(`${name} timed out after ${limitMs} ms without an answer from Yak`, true));
    }, limitMs);
    timer.unref?.();
    pending.set(callId, { resolve, timer });
    write({ type: 'yak.tool_call', call_id: callId, tool: name, input });
  });

  // Each definition is what PHP sends in start.yakTools: { name, description, inputSchema (JSON Schema), alwaysLoad }.
  // alwaysLoad tools are offered at the start; the others wait behind a tool search, which costs one extra model turn.
  const define = ({ name, description, inputSchema, alwaysLoad }) => tool(name, description, z.fromJSONSchema(inputSchema).shape, (input) => call(name, input), { alwaysLoad: alwaysLoad === true });

  const settle = (callId, result) => {
    const entry = pending.get(callId);
    if (!entry) return;
    pending.delete(callId);
    clearTimeout(entry.timer);
    entry.resolve(result);
  };

  return {
    call,
    // A start can allow slower answers, such as those that wait for a place for a sandbox.
    waitUpTo(milliseconds) { limitMs = milliseconds; },
    // PHP lists only the tools that have an answer in this session, so the agent is offered nothing else.
    createServer: (definitions) => createSdkMcpServer({ name: 'yak', tools: definitions.map(define) }),
    resolveToolResult(command) {
      const text = typeof command.content === 'string' ? command.content : JSON.stringify(command.content ?? '');
      const result = textResult(text, !!command.is_error);
      // An image that Claude has to look at, such as a screenshot it took.
      if (command.image) result.content.push({ type: 'image', data: command.image.data, mimeType: command.image.mimeType });
      settle(command.call_id, result);
    },
    rejectAll(message) {
      for (const callId of [...pending.keys()]) settle(callId, textResult(message, true));
    },
  };
}
