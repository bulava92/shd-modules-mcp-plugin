import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const CANONICAL_MCP_URL = 'https://tun.shd.guru/mcp';

test('.mcp.json uses the canonical SHD MCP endpoint and OAuth resource', async () => {
  const raw = await readFile(new URL('../plugins/shd-mcp-plugin/.mcp.json', import.meta.url), 'utf8');
  const config = JSON.parse(raw);

  assert.equal(config.mcpServers?.shd?.type, 'http');
  assert.equal(config.mcpServers?.shd?.url, CANONICAL_MCP_URL);
  assert.equal(config.mcpServers?.shd?.oauth_resource, CANONICAL_MCP_URL);
});

test('CHATGPT-SETUP.md and plugin READMEs advertise the canonical MCP endpoint', async () => {
  const chatgptSetup = await readFile(new URL('../CHATGPT-SETUP.md', import.meta.url), 'utf8');
  assert.match(chatgptSetup, /Create a custom app with this MCP endpoint:\s+`https:\/\/tun\.shd\.guru\/mcp`/);
  assert.match(chatgptSetup, /Keep the app URL as\s+`https:\/\/tun\.shd\.guru\/mcp`/);

  const rootReadme = await readFile(new URL('../README.md', import.meta.url), 'utf8');
  assert.ok(rootReadme.includes(`\`${CANONICAL_MCP_URL}\``));
  assert.ok(!rootReadme.includes('https://shd.xyz.su/mcp'));

  const readmeDetails = await readFile(new URL('../docs/readme-details.md', import.meta.url), 'utf8');
  assert.ok(readmeDetails.includes(`set the MCP URL to \`${CANONICAL_MCP_URL}\``));
  assert.ok(!readmeDetails.includes('https://shd.xyz.su/mcp'));

  const pluginReadme = await readFile(new URL('../plugins/shd-mcp-plugin/README.md', import.meta.url), 'utf8');
  assert.ok(pluginReadme.includes(`The package points to \`${CANONICAL_MCP_URL}\``));
  assert.ok(!pluginReadme.includes('https://shd.xyz.su/mcp'));
});
