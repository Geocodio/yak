import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createConnectionServers } from '../lib/connections.mjs';
import { createYakTools } from '../lib/yak-tools.mjs';
import { fakeTool, fakeCreateSdkMcpServer } from './helpers/fake-sdk.mjs';

const schema = { type: 'object', properties: { query: { type: 'string', description: 'SQL' }, limit: { type: 'integer', minimum: 1 } }, required: ['query'], additionalProperties: false };
const analytics = { slug: 'analytics', name: 'Analytics', tools: [{ name: 'run_query', description: 'Run a read-only query.', inputSchema: schema }] };

async function connect(server) {
  const [clientSide, serverSide] = InMemoryTransport.createLinkedPair();
  await server.instance.connect(serverSide);
  const client = new Client({ name: 'test', version: '1' });
  await client.connect(clientSide);
  return client;
}

test('a connection tool keeps its name, description and schema', async () => {
  const servers = createConnectionServers({ connections: [analytics], call: async () => ({ content: [] }) });
  assert.equal(servers.analytics.type, 'sdk');
  const { tools } = await (await connect(servers.analytics)).listTools();
  assert.deepEqual(tools.map(({ name, description, inputSchema }) => ({ name, description, inputSchema })), [{ name: 'run_query', description: 'Run a read-only query.', inputSchema: schema }]);
});

test('a connection call goes to Yak and returns its answer', async () => {
  const written = [];
  const yak = createYakTools({ write: (line) => written.push(line), randomUuid: () => 'call-1', tool: fakeTool, createSdkMcpServer: fakeCreateSdkMcpServer });
  const servers = createConnectionServers({ connections: [analytics], call: yak.call });
  const client = await connect(servers.analytics);
  const pending = client.callTool({ name: 'run_query', arguments: { query: 'select 1' } });
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(written, [{ type: 'yak.tool_call', call_id: 'call-1', tool: 'connection_call', input: { connection: 'analytics', tool: 'run_query', arguments: { query: 'select 1' } } }]);
  yak.resolveToolResult({ type: 'tool_result', call_id: 'call-1', is_error: false, content: '1 row' });
  assert.deepEqual((await pending).content, [{ type: 'text', text: '1 row' }]);
});

test('no connections, no server', () => {
  assert.deepEqual(createConnectionServers({ connections: [], call: async () => ({}) }), {});
  assert.deepEqual(createConnectionServers({ call: async () => ({}) }), {});
});

test('two connections with the same tool name do not mix', async () => {
  const calls = [];
  const other = { slug: 'billing', name: 'Billing', tools: [{ name: 'run_query', description: 'Billing query.', inputSchema: { type: 'object' } }] };
  const servers = createConnectionServers({ connections: [analytics, other], call: async (name, input) => { calls.push(input); return { content: [{ type: 'text', text: input.connection }] }; } });
  assert.deepEqual(Object.keys(servers), ['analytics', 'billing']);
  const billing = await connect(servers.billing);
  assert.equal((await billing.listTools()).tools[0].description, 'Billing query.');
  assert.equal((await billing.callTool({ name: 'run_query', arguments: {} })).content[0].text, 'billing');
  assert.equal(calls[0].connection, 'billing');
});

test('a tool answer with is_error true is an MCP error result', async () => {
  const yak = createYakTools({ write: () => {}, randomUuid: () => 'call-1', tool: fakeTool, createSdkMcpServer: fakeCreateSdkMcpServer });
  const client = await connect(createConnectionServers({ connections: [analytics], call: yak.call }).analytics);
  const pending = client.callTool({ name: 'run_query', arguments: { query: 'x' } });
  await new Promise((resolve) => setImmediate(resolve));
  yak.resolveToolResult({ call_id: 'call-1', is_error: true, content: 'Analytics did not answer.' });
  const result = await pending;
  assert.equal(result.isError, true);
  assert.equal(result.content[0].text, 'Analytics did not answer.');
});
