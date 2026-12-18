import { existsSync } from 'node:fs';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import pino from 'pino';
import { ConfigError, loadConfig } from './config.js';
import { LaravelClient } from './laravel-client.js';
import { createLogger } from './logger.js';
import { buildMcpServer } from './mcp.js';

/**
 * Local entry: the same tools over stdio, started by Claude Desktop on the owner's own computer (claude_desktop_config.json → mcpServers).
 * This is the mode where upload_creative_asset works, because the process can read local files (MCP_UPLOAD_DIR).
 * Needs LARAVEL_BASE_URL and LARAVEL_SERVICE_TOKEN; logs go to stderr, stdout carries the protocol.
 */
async function main(): Promise<void> {
  if (existsSync('.env')) process.loadEnvFile('.env');
  let config;
  try {
    // No HTTP listener here, so there is nothing for the HTTP bearer to protect: Claude Desktop owns the pipe.
    config = loadConfig({ ...process.env, MCP_BEARER_TOKEN: process.env.MCP_BEARER_TOKEN ?? 'stdio-mode-has-no-http-listener-000' });
  } catch (err) {
    console.error(err instanceof ConfigError ? err.message : 'Failed to load configuration');
    process.exit(1);
  }
  const logger = createLogger(config.logLevel, pino.destination(2));
  const laravel = new LaravelClient({ ...config.laravel, logger });
  const server = buildMcpServer({ laravel, logger, panelUrl: config.panelUrl, ...(config.uploadDir ? { uploadDir: config.uploadDir } : {}) });
  await server.connect(new StdioServerTransport());
}

void main();
