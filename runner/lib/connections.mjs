import { Server } from '@modelcontextprotocol/sdk/server/index.js';
import { ListToolsRequestSchema, CallToolRequestSchema } from '@modelcontextprotocol/sdk/types.js';

// One in-process MCP server per connection, keyed by slug. The low-level Server passes each remote
// inputSchema through unchanged; every call goes to Yak as connection_call, which answers with an MCP result.
export function createConnectionServers({ connections = [], call }) {
  const servers = {};
  for (const { slug, name, tools = [] } of connections ?? []) {
    const instance = new Server({ name: name || slug, version: '1.0.0' }, { capabilities: { tools: {} } });
    instance.setRequestHandler(ListToolsRequestSchema, async () => ({
      tools: tools.map(({ name: toolName, description, inputSchema }) => ({ name: toolName, description, inputSchema })),
    }));
    instance.setRequestHandler(CallToolRequestSchema, async ({ params }) => call('connection_call', { connection: slug, tool: params.name, arguments: params.arguments ?? {} }));
    servers[slug] = { type: 'sdk', name: slug, instance };
  }
  return servers;
}
