import { Server } from '@modelcontextprotocol/sdk/server/index.js';
import { ListToolsRequestSchema, CallToolRequestSchema } from '@modelcontextprotocol/sdk/types.js';
import { z } from 'zod';
import crypto from 'crypto';
import { McpAuthContext } from './types';
import { hasScope } from './auth';
import { enforceMcpRateLimit } from './rate-limit';
import { logMcpToolExecution } from './audit';
import { MCP_TOOLS } from './tools';

/**
 * JSON Schema for a tool's arguments, as MCP clients expect it: a top-level `type: "object"`.
 * Uses zod's own converter; the old zod-to-json-schema package only understands zod 3 and returned `{}`
 * for these zod 4 schemas, which made Claude, ChatGPT and the official MCP client reject `tools/list`.
 */
export function toolInputJsonSchema(schema: z.ZodTypeAny): Record<string, unknown> {
  const json = z.toJSONSchema(schema, { target: 'draft-7', io: 'input', unrepresentable: 'any' }) as Record<string, unknown>;
  delete json.$schema;
  if (json.type !== 'object') return { type: 'object', properties: {} };
  return json;
}

/**
 * Creates and configures an isolated Crescelo MCP Server instance bound strictly
 * to the authenticated tenant context.
 */
export function createCresceloMcpServer(auth: McpAuthContext): Server {
  const server = new Server(
    {
      name: 'crescelo-mcp-server',
      version: '1.0.0',
    },
    {
      capabilities: {
        tools: {},
      },
      instructions:
        'Official Crescelo MCP Server. Provides AI agents with secure, verified access to customer knowledge bases, live appointments & bookings, services, leads, and store products. Workspace context is bound automatically.',
    }
  );

  // 1. List Tools Handler: Exposes only tools permitted by the token's scopes
  server.setRequestHandler(ListToolsRequestSchema, async () => ({
    // A token only sees the tools its scopes let it call, so the AI never plans around a tool that will refuse it.
    tools: MCP_TOOLS.filter((tool) => hasScope(auth, tool.requiredScope)).map((tool) => ({
      name: tool.name,
      description: tool.description,
      inputSchema: toolInputJsonSchema(tool.inputSchema),
      annotations: tool.annotations,
    })),
  }));

  // 2. Call Tool Handler: Executes tool with authentication, rate limiting, and audit logging
  server.setRequestHandler(CallToolRequestSchema, async (request) => {
    const toolName = request.params.name;
    const rawArgs = request.params.arguments || {};
    const requestId = 'mcp_req_' + crypto.randomBytes(8).toString('hex');
    const startTime = performance.now();

    const toolDef = MCP_TOOLS.find((t) => t.name === toolName);
    if (!toolDef) {
      void logMcpToolExecution({
        workspaceId: auth.workspaceId,
        userId: auth.userId,
        tokenId: auth.tokenId,
        tool: toolName,
        requestId,
        success: false,
        durationMs: performance.now() - startTime,
        errorCode: 'NOT_FOUND',
        metadata: { error: `Tool '${toolName}' is not recognized` },
      });

      return {
        isError: true,
        content: [
          {
            type: 'text',
            text: JSON.stringify({
              error: `Tool '${toolName}' not found. Available tools: ${MCP_TOOLS.map((t) => t.name).join(', ')}`,
              code: 'NOT_FOUND',
            }),
          },
        ],
      };
    }

    // 2.1 Enforce Rate Limiting
    const rateLimitCheck = enforceMcpRateLimit(auth, toolName);
    if (!rateLimitCheck.allowed) {
      void logMcpToolExecution({
        workspaceId: auth.workspaceId,
        userId: auth.userId,
        tokenId: auth.tokenId,
        tool: toolName,
        requestId,
        success: false,
        durationMs: performance.now() - startTime,
        errorCode: 'RATE_LIMITED',
        metadata: { error: rateLimitCheck.error },
      });

      return {
        isError: true,
        content: [
          {
            type: 'text',
            text: JSON.stringify({
              error: rateLimitCheck.error || 'Rate limit exceeded for tool execution.',
              code: 'RATE_LIMITED',
            }),
          },
        ],
      };
    }

    // 2.2 Validate Input Parameters against Zod Schema
    const parseResult = toolDef.inputSchema.safeParse(rawArgs);
    if (!parseResult.success) {
      const validationErrorMsg = parseResult.error.issues
        .map((iss) => `${iss.path.join('.')}: ${iss.message}`)
        .join('; ');

      void logMcpToolExecution({
        workspaceId: auth.workspaceId,
        userId: auth.userId,
        tokenId: auth.tokenId,
        tool: toolName,
        requestId,
        success: false,
        durationMs: performance.now() - startTime,
        errorCode: 'VALIDATION_ERROR',
        metadata: { error: validationErrorMsg },
      });

      return {
        isError: true,
        content: [
          {
            type: 'text',
            text: JSON.stringify({
              error: `Invalid tool parameters: ${validationErrorMsg}`,
              code: 'VALIDATION_ERROR',
              details: parseResult.error.issues,
            }),
          },
        ],
      };
    }

    // 2.3 Execute Tool Handler
    try {
      const output = await toolDef.handler(parseResult.data, auth);
      const durationMs = performance.now() - startTime;

      void logMcpToolExecution({
        workspaceId: auth.workspaceId,
        userId: auth.userId,
        tokenId: auth.tokenId,
        tool: toolName,
        requestId,
        success: true,
        durationMs,
        metadata: {
          arguments: rawArgs,
          status: output?.status || 'success',
        },
      });

      return {
        content: [
          {
            type: 'text',
            text: typeof output === 'string' ? output : JSON.stringify(output, null, 2),
          },
        ],
      };
    } catch (err: any) {
      const durationMs = performance.now() - startTime;
      const errorCode = err.code || 'INTERNAL_ERROR';
      const errorMessage = err.message || 'An unexpected error occurred while executing the tool.';

      void logMcpToolExecution({
        workspaceId: auth.workspaceId,
        userId: auth.userId,
        tokenId: auth.tokenId,
        tool: toolName,
        requestId,
        success: false,
        durationMs,
        errorCode,
        metadata: {
          arguments: rawArgs,
          error: errorMessage,
        },
      });

      return {
        isError: true,
        content: [
          {
            type: 'text',
            text: JSON.stringify({
              error: errorMessage,
              code: errorCode,
            }),
          },
        ],
      };
    }
  });

  return server;
}
