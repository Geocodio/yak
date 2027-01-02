import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import { z } from 'zod';
import { createYakTools, TOOL_CALL_TIMEOUT_MS } from '../lib/yak-tools.mjs';
import { fakeTool, fakeCreateSdkMcpServer, yakToolDefinitions } from './helpers/fake-sdk.mjs';

function setup(options = {}) {
  const written = [];
  let counter = 0;
  const yak = createYakTools({
    write: (object) => written.push(object),
    randomUuid: () => `call-${++counter}`,
    tool: fakeTool,
    createSdkMcpServer: fakeCreateSdkMcpServer,
    ...options,
  });
  const definitions = options.definitions ?? yakToolDefinitions;
  const createServer = () => yak.createServer(definitions);
  const byName = (name) => createServer().instance.tools.find((entry) => entry.name === name);
  return { yak, written, byName, createServer };
}

test('it writes a yak.tool_call line with a fresh call_id and resolves on tool_result', async () => {
  const { yak, written, byName } = setup();
  const pending = byName('list_threads').handler({});
  assert.deepEqual(written, [{ type: 'yak.tool_call', call_id: 'call-1', tool: 'list_threads', input: {} }]);
  yak.resolveToolResult({ type: 'tool_result', call_id: 'call-1', is_error: false, content: 'two threads' });
  assert.deepEqual(await pending, { content: [{ type: 'text', text: 'two threads' }] });
});

test('it returns an error result when is_error is true', async () => {
  const { yak, byName } = setup();
  const pending = byName('send_message').handler({ to: 'a', text: 'b' });
  yak.resolveToolResult({ call_id: 'call-1', is_error: true, content: 'no such thread' });
  assert.deepEqual(await pending, { content: [{ type: 'text', text: 'no such thread' }], isError: true });
});

test('it hands Claude the image of a tool result to look at', async () => {
  const { yak, byName } = setup();
  const pending = byName('list_threads').handler({});
  yak.resolveToolResult({ call_id: 'call-1', is_error: false, content: 'the page', image: { data: 'AAAA', mimeType: 'image/webp' } });
  assert.deepEqual(await pending, { content: [{ type: 'text', text: 'the page' }, { type: 'image', data: 'AAAA', mimeType: 'image/webp' }] });
});

test('it times out after timeoutMs with an error result and forgets the call', async (context) => {
  context.mock.timers.enable({ apis: ['setTimeout'] });
  const { yak, byName } = setup({ timeoutMs: 50 });
  const pending = byName('list_threads').handler({});
  context.mock.timers.tick(50);
  const result = await pending;
  assert.equal(result.isError, true);
  assert.match(result.content[0].text, /timed out/);
  yak.resolveToolResult({ call_id: 'call-1', is_error: false, content: 'late' });
  assert.equal(TOOL_CALL_TIMEOUT_MS, 120000);
});

test('it ignores a tool_result for an unknown or already settled call_id', async () => {
  const { yak, byName } = setup();
  yak.resolveToolResult({ call_id: 'nope', is_error: false, content: 'x' });
  const pending = byName('list_threads').handler({});
  yak.resolveToolResult({ call_id: 'call-1', is_error: false, content: 'first' });
  yak.resolveToolResult({ call_id: 'call-1', is_error: true, content: 'second' });
  assert.equal((await pending).content[0].text, 'first');
});

test('it uses a unique call_id per call', () => {
  const { written, byName } = setup();
  byName('list_threads').handler({});
  byName('list_threads').handler({});
  assert.deepEqual(written.map((line) => line.call_id), ['call-1', 'call-2']);
});

test('it answers every pending call with an error on rejectAll', async () => {
  const { yak, byName } = setup();
  const pending = byName('list_threads').handler({});
  yak.rejectAll('runner ended');
  assert.deepEqual(await pending, { content: [{ type: 'text', text: 'runner ended' }], isError: true });
});

test('it defines exactly the Yak tools of the schema fixture on a server named yak', () => {
  const { createServer } = setup();
  assert.equal(createServer().name, 'yak');
  assert.deepEqual(createServer().instance.tools.map((entry) => entry.name).sort(),
    ['add_repository', 'add_to_project', 'answer_decision', 'answer_question', 'approve_plan', 'ask_review_questions', 'assign_thread_owner', 'automation_inventory', 'automation_runs', 'close_thread', 'create_thread', 'describe_held_step', 'find_threads', 'finish_run', 'fix_ci', 'interrupt_thread', 'link_linear_issue', 'list_automations', 'list_decisions', 'list_threads', 'mark_review_item', 'merge_pull_request', 'offer_choice', 'propose_automation', 'propose_plan', 'queue_review_reply', 'raise_decision', 'read_thread', 'record_reading', 'report_joint_test', 'report_note_outcome', 'request_access', 'request_details', 'request_follow_up_review', 'request_github_link', 'request_preview', 'request_refresh', 'request_review', 'request_walkthrough', 'review_items', 'run_automation', 'schedule_follow_up', 'send_api_request', 'send_message', 'set_checklist', 'set_merge_order', 'set_remaining_work', 'spawn_thread', 'start_thread', 'suggest_change', 'thread_pull_request', 'thread_status', 'update_review_questions', 'update_steps', 'wait_for_thread']);
});

test('spawn_thread says to use the Agent tool for work in this checkout', () => {
  const { byName } = setup();
  const description = byName('spawn_thread').description;
  assert.match(description, /its own branch, another repository, its own pull request or its own preview/);
  assert.match(description, /Agent tool/);
  assert.match(description, /`research` is read-only with no branch or pull request, runs in the sandbox of this thread, and may take `repo`/);
  assert.match(description, /`implement` gets its own sandbox and branch: without `repo` you merge its branch into yours/);
  assert.match(description, /for two or more pull requests side by side, use propose_plan/);
  assert.match(description, /start a `research` sub-thread with `repo`/);
  assert.match(description, /comes back to this thread as a message on its own/);
  assert.match(description, /do not tell the person to go check it/);
});

test('it validates inputs with zod', () => {
  const { byName } = setup();
  const spawn = byName('spawn_thread').schema;
  const parsed = spawn.parse({ name: 'n', brief: 'b' });
  assert.equal(parsed.kind, 'general');
  assert.throws(() => spawn.parse({ name: 'n', brief: 'b', kind: 'bogus' }));
  assert.throws(() => spawn.parse({ name: 'n' }));
  assert.equal(spawn.parse({ name: 'n', brief: 'b', model: 'm', repo: 'r' }).repo, 'r');
  assert.equal(spawn.parse({ name: 'n', brief: 'b', effort: 'max' }).effort, 'max');
  assert.throws(() => spawn.parse({ name: 'n', brief: 'b', effort: 'extreme' }));
  assert.throws(() => byName('send_message').schema.parse({ to: 'a' }));
  assert.throws(() => byName('add_repository').schema.parse({}));
  assert.deepEqual(byName('list_threads').schema.parse({}), {});
  assert.deepEqual(byName('request_refresh').schema.parse({}), {});
});

test('report_joint_test takes the keys of the parts that must change', () => {
  const { byName } = setup();
  const schema = byName('report_joint_test').schema;
  assert.deepEqual(schema.parse({ passed: false, summary: 'x', must_change: ['site'] }).must_change, ['site']);
  assert.equal(schema.parse({ passed: true, summary: 'x' }).must_change, undefined);
  assert.throws(() => schema.parse({ passed: false, summary: 'x', must_change: 'site' }));
});

test('report_note_outcome takes a number, done or not_done, and a summary', () => {
  const { byName } = setup();
  const schema = byName('report_note_outcome').schema;
  assert.deepEqual(schema.parse({ note: 2, outcome: 'done', summary: 'x' }), { note: 2, outcome: 'done', summary: 'x' });
  assert.throws(() => schema.parse({ outcome: 'done' }));
  assert.throws(() => schema.parse({ note: 2, outcome: 'maybe', summary: 'x' }));
});

test('raise_decision takes first_request, second_request and reason and forwards them', () => {
  const { written, byName } = setup();
  const tool = byName('raise_decision');
  const input = { first_request: 'Group the board by stage', second_request: 'Group the board by owner', reason: 'Both change the grouping.' };
  assert.deepEqual(tool.schema.parse(input), input);
  assert.throws(() => tool.schema.parse({ first_request: 'a', second_request: 'b' }));
  assert.match(tool.description, /^Raise a decision for the team when a new request would undo or contradict a request another person completed in this thread\. Nothing is changed until a person decides\./);
  tool.handler(input);
  assert.deepEqual(written[0], { type: 'yak.tool_call', call_id: 'call-1', tool: 'raise_decision', input });
});

test('it forwards the validated input unchanged in the tool_call line', () => {
  const { written, byName } = setup();
  const input = { name: 'n', brief: 'b', kind: 'mockup', model: 'm' };
  byName('spawn_thread').handler(input);
  assert.deepEqual(written[0].input, input);
  assert.equal(written[0].tool, 'spawn_thread');
});

test('set_merge_order forwards the repository list in the tool_call line', () => {
  const { written, byName } = setup();
  byName('set_merge_order').handler({ repos: ['acme/lib', 'acme/app'] });
  assert.deepEqual(written[0], { type: 'yak.tool_call', call_id: 'call-1', tool: 'set_merge_order', input: { repos: ['acme/lib', 'acme/app'] } });
});

test('propose_plan takes 1 to 12 parts and sends a flag only when Claude set it, so a correction keeps what the plan has', () => {
  const { byName } = setup();
  const schema = byName('propose_plan').schema;
  const part = (key) => ({ key, name: key, title: key, repo: 'acme/app', brief: 'b' });
  const parsed = schema.parse({ headline: 'h', parts: [part('a')] });
  assert.equal('wait_for_approval' in parsed, false);
  assert.equal('needs_joint_test' in parsed, false);
  assert.throws(() => schema.parse({ headline: 'h', parts: [] }));
  assert.equal(schema.parse({ headline: 'h', parts: Array.from({ length: 12 }, (_, index) => part(`p${index}`)) }).parts.length, 12);
  assert.throws(() => schema.parse({ headline: 'h', parts: Array.from({ length: 13 }, (_, index) => part(`p${index}`)) }));
  assert.throws(() => schema.parse({ headline: 'h', parts: [{ key: 'a' }] }));
  assert.match(byName('propose_plan').description, /starts all parts at once, unless wait_for_approval is true/);
  assert.match(byName('propose_plan').description, /The parts write all of that code, also in this thread's own repository/);
  const fields = z.toJSONSchema(schema).properties.parts.items.properties;
  for (const [name, field] of Object.entries(fields)) assert.ok(field.description, `${name} says what it is for`);
});

test('the other new tools validate their limits', () => {
  const { byName } = setup();
  assert.throws(() => byName('update_steps').schema.parse({ steps: Array.from({ length: 31 }, () => ({ title: 't', state: 'done' })) }));
  assert.throws(() => byName('update_steps').schema.parse({ steps: [{ title: 't', state: 'later' }] }));
  assert.throws(() => byName('find_threads').schema.parse({ limit: 51 }));
  assert.throws(() => byName('find_threads').schema.parse({ limit: 0 }));
  assert.throws(() => byName('find_threads').schema.parse({ state: 'stuck' }));
  assert.throws(() => byName('set_checklist').schema.parse({ items: [{ text: 't', target: 'nowhere' }] }));
  assert.throws(() => byName('finish_run').schema.parse({ outcome: 'maybe' }));
  assert.deepEqual(byName('request_walkthrough').schema.parse({}), {});
});

test('it marks the tools PHP flags alwaysLoad and leaves the others to tool search', () => {
  const { createServer } = setup({ definitions: yakToolDefinitions.map((definition) => ({ ...definition, alwaysLoad: ['update_steps', 'propose_plan'].includes(definition.name) })) });
  const loaded = createServer().instance.tools.filter((entry) => entry.alwaysLoad).map((entry) => entry.name).sort();
  assert.deepEqual(loaded, ['propose_plan', 'update_steps']);
});

test('it offers only the tools in the list PHP sends', () => {
  const { createServer } = setup({ definitions: yakToolDefinitions.filter((definition) => !['spawn_thread', 'finish_run'].includes(definition.name)) });
  const names = createServer().instance.tools.map((entry) => entry.name);
  assert.equal(names.includes('spawn_thread'), false);
  assert.equal(names.includes('finish_run'), false);
  assert.equal(names.length, yakToolDefinitions.length - 2);
});

test('it builds a tool from a JSON schema with enums, defaults, nested arrays, patterns and records', () => {
  const definitions = [{ name: 'sample', description: 'd', alwaysLoad: false, inputSchema: {
    type: 'object',
    properties: {
      kind: { type: 'string', enum: ['a', 'b'], default: 'a' },
      items: { type: 'array', minItems: 1, items: { type: 'object', properties: { at: { type: 'string', pattern: '^\\d{2}:\\d{2}$' } }, required: ['at'] } },
      arguments: { type: 'object', additionalProperties: { type: 'string' } },
      note: { type: 'string', description: 'say why' },
    },
    required: ['items'],
  } }];
  const schema = setup({ definitions }).byName('sample').schema;
  assert.equal(schema.parse({ items: [{ at: '09:30' }] }).kind, 'a');
  assert.deepEqual(schema.parse({ items: [{ at: '09:30' }], arguments: { x: 'y' } }).arguments, { x: 'y' });
  assert.throws(() => schema.parse({ items: [] }));
  assert.throws(() => schema.parse({ items: [{ at: 'later' }] }));
  assert.throws(() => schema.parse({ items: [{ at: '09:30' }], kind: 'c' }));
  assert.throws(() => schema.parse({ items: [{ at: '09:30' }], arguments: { x: 1 } }));
  assert.equal(z.toJSONSchema(schema).properties.note.description, 'say why');
});

test('request_details sends its source and need to Yak', async () => {
  const { yak, written, byName } = setup();
  const pending = byName('request_details').handler({ source: 'the staging log', needed: 'the last error' });
  assert.deepEqual(written, [{ type: 'yak.tool_call', call_id: 'call-1', tool: 'request_details', input: { source: 'the staging log', needed: 'the last error' } }]);
  yak.resolveToolResult({ call_id: 'call-1', is_error: false, content: 'ok' });
  await pending;
});

test('send_api_request defaults to GET and keep, and limits its lists', () => {
  const { byName } = setup();
  const { schema } = byName('send_api_request');
  const parsed = schema.parse({ name: 'rejects a bad order id', expected_status: 422, path: '/v1/orders' });
  assert.equal(parsed.method, 'GET');
  assert.equal(parsed.keep, true);
  assert.throws(() => schema.parse({ name: 'n', expected_status: 99, path: '/' }));
  assert.throws(() => schema.parse({ name: 'n', expected_status: 200, path: '/', method: 'TRACE' }));
  assert.throws(() => schema.parse({ name: 'n', expected_status: 200, path: '/', shows: ['a', 'b', 'c', 'd'] }));
  assert.match(byName('send_api_request').description, /compares the status/);
  assert.match(byName('send_api_request').description, /behavior/);
});

test('send_api_request takes an optional base_branch_port between 1024 and 65535', () => {
  const { schema, description } = (() => { const { byName } = setup(); return byName('send_api_request'); })();
  const base = { name: 'n', expected_status: 200, path: '/v1/orders' };
  assert.equal(schema.parse(base).base_branch_port, undefined);
  assert.equal(schema.parse({ ...base, base_branch_port: 3100 }).base_branch_port, 3100);
  for (const port of [1023, 65536, 3100.5, '3100']) assert.throws(() => schema.parse({ ...base, base_branch_port: port }));
  assert.match(description, /base_branch_port/);
});

test('send_api_request sends a call_id that is a real UUID by default', () => {
  const { written, byName } = setup({ randomUuid: undefined });
  byName('send_api_request').handler({ name: 'n', expected_status: 200, path: '/' });
  assert.match(written[0].call_id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
});

test('a start can allow slower answers', async () => {
  const tools = createYakTools({ write: () => {}, timeoutMs: 60_000 });
  tools.waitUpTo(5);
  // The limit's own timer does not keep the process alive.
  const alive = setTimeout(() => {}, 1_000);
  const result = await tools.call('slow', {});
  clearTimeout(alive);
  assert.equal(result.isError, true);
  assert.match(result.content[0].text, /after 5 ms/);
});
