import { describe, it, expect } from 'vitest';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createCresceloMcpServer } from '../server';
import { MCP_TOOLS } from '../tools';
import { ALL_MCP_SCOPES, McpAuthContext, McpScope } from '../types';

function ctx(scopes: McpScope[]): McpAuthContext {
  return { authenticated: true, workspaceId: 'ws_list_test', userId: 'u1', tokenName: 't', tokenId: 'tok_1', scopes };
}

// Talks to the server through the official MCP client, which validates the tools/list response the way
// Claude, ChatGPT and Cursor do: it rejects a tool whose inputSchema is not `{ type: "object" }`.
async function listWith(scopes: McpScope[]) {
  const server = createCresceloMcpServer(ctx(scopes));
  const [clientSide, serverSide] = InMemoryTransport.createLinkedPair();
  await server.connect(serverSide);
  const client = new Client({ name: 'test', version: '1.0.0' });
  await client.connect(clientSide);
  const { tools } = await client.listTools();
  await client.close();
  return tools;
}

describe('MCP tools/list', () => {
  it('gives every tool an object schema that names its arguments', async () => {
    const tools = await listWith(ALL_MCP_SCOPES);
    expect(tools).toHaveLength(MCP_TOOLS.length);
    for (const t of tools) {
      expect(t.inputSchema.type).toBe('object');
      expect(t.inputSchema.$schema).toBeUndefined();
    }
    const booking = tools.find((t) => t.name === 'create_booking')!;
    expect(Object.keys(booking.inputSchema.properties || {})).toEqual(
      expect.arrayContaining(['date', 'timeSlot', 'customerName', 'customerEmail', 'confirmed'])
    );
    expect(booking.inputSchema.required).toEqual(expect.arrayContaining(['date', 'timeSlot', 'customerName', 'customerEmail']));
    expect(booking.inputSchema.required).not.toContain('confirmed');
  });

  it('lists only the tools the token is scoped for', async () => {
    const tools = await listWith(['business:read', 'services:read']);
    const names = tools.map((t) => t.name).sort();
    const expected = MCP_TOOLS.filter((t) => t.requiredScope === 'business:read' || t.requiredScope === 'services:read')
      .map((t) => t.name)
      .sort();
    expect(names).toEqual(expected);
    expect(names).not.toContain('create_booking');
  });
});
