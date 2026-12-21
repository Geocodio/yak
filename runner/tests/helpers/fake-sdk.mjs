import { readFileSync } from 'node:fs';
import { PassThrough } from 'node:stream';
import { z } from 'zod';
import { createRunner } from '../../lib/runner.mjs';
import { snapshotSettingsFiles } from '../../lib/options.mjs';

export const SECRET = 'ghp_secret_passthrough_value';
export const PLACEHOLDER = 'yakph-0123456789abcdef';
export const BASE_URL = 'http://10.0.0.1:8787';

// The tool list PHP sends in start.yakTools, taken from the schema fixture the PHP tests check.
export const yakToolDefinitions = Object.entries(JSON.parse(readFileSync(new URL('../../../tests/Fixtures/mcp/tool-schemas.json', import.meta.url), 'utf8')))
  .map(([name, definition]) => ({ name, alwaysLoad: false, ...definition }));

// The host records the settings baseline before any agent runs; here that is the files as they are when the start is built.
export const start = (extra = {}) => {
  const line = {
    type: 'start',
    model: 'claude-haiku-4-5',
    cwd: '/workspace',
    claudeConfigDir: '/home/yak/.claude-thread',
    placeholder: PLACEHOLDER,
    anthropicBaseUrl: BASE_URL,
    yakTools: yakToolDefinitions,
    ...extra,
  };
  return 'settingsBaseline' in extra ? line : { ...line, settingsBaseline: snapshotSettingsFiles(line) };
};

// Fake SDK surface: tool() and createSdkMcpServer() return plain descriptors the tests can inspect.
// The real tool() takes a zod raw shape, so the fake wraps it into an object schema for parse().
export const fakeTool = (name, description, shape, handler, extras = {}) => ({ name, description, schema: z.object(shape), handler, alwaysLoad: extras.alwaysLoad === true });
export const fakeCreateSdkMcpServer = ({ name, tools }) => ({ type: 'sdk', name, instance: { tools } });

export function createHarness({ messages = [], interruptHangs = false, throwAfter = null, stopTask = async () => {}, supportedCommands = [], contextUsage = null, environment = { GH_TOKEN: SECRET }, yakTools, runnerOptions = {} } = {}) {
  const input = new PassThrough();
  const written = [];
  const output = { write: (chunk) => written.push(chunk) };
  const calls = { options: null, prompts: [], setModel: [], applyFlagSettings: [], interrupts: 0, closes: 0, stopTask: [], contextUsage: [] };
  let release;
  let released = false;
  const gate = new Promise((resolve) => { release = () => { released = true; wakeLater?.(); resolve(); }; });
  // Messages a test sends after the run began, to interleave them with timers.
  const later = [];
  let wakeLater = null;

  const query = ({ prompt, options }) => {
    calls.options = options;
    const generator = (async function* () {
      (async () => { for await (const line of prompt) calls.prompts.push(line); })();
      for (const message of messages) yield message;
      if (throwAfter) throw new Error(throwAfter);
      while (!released) {
        if (later.length) { yield later.shift(); continue; }
        await new Promise((resolve) => { wakeLater = resolve; });
      }
    })();
    generator.setModel = async (model) => { calls.setModel.push(model); };
    generator.applyFlagSettings = async (settings) => { calls.applyFlagSettings.push(settings); };
    generator.interrupt = () => { calls.interrupts += 1; return interruptHangs ? new Promise(() => {}) : Promise.resolve(); };
    // The real close() ends the session; the fake ends its message stream.
    generator.close = () => { calls.closes += 1; release(); };
    generator.supportedCommands = async () => supportedCommands;
    generator.getContextUsage = async (opts) => { calls.contextUsage.push(opts); if (contextUsage instanceof Error) throw contextUsage; return contextUsage; };
    generator.stopTask = async (taskId) => { calls.stopTask.push(taskId); return stopTask(taskId); };
    return generator;
  };

  const exited = new Promise((resolve) => {
    createRunner({ query, input, output, exit: resolve, environment, tool: fakeTool, createSdkMcpServer: fakeCreateSdkMcpServer, yakTools, ...runnerOptions });
  });
  const send = (object) => input.write(JSON.stringify(object) + '\n');
  const lines = () => written.join('').split('\n').filter(Boolean).map((line) => JSON.parse(line));
  const tick = () => new Promise((resolve) => setTimeout(resolve, 20));

  const push = (message) => { later.push(message); wakeLater?.(); };

  return { send, lines, exited, calls, tick, release, input, written, push };
}
