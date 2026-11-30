import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mcpClientConfigs } from '../../resources/js/lib/mcpClients.js';

const url = 'https://stock.example.com/mcp';

test('every client is given the address and the token', () => {
    const configs = mcpClientConfigs(url, '1|secret');
    for (const [client, text] of Object.entries(configs)) {
        assert.ok(text.includes(url), client);
        assert.ok(text.includes('Bearer 1|secret'), client);
    }
});

test('the files to paste are valid JSON', () => {
    const configs = mcpClientConfigs(url, '1|secret');
    assert.deepEqual(JSON.parse(configs.cursor), {
        mcpServers: { inventoros: { url, headers: { Authorization: 'Bearer 1|secret' } } },
    });
    const desktop = JSON.parse(configs.claudeDesktop).mcpServers.inventoros;
    assert.deepEqual(desktop.args, ['-y', 'mcp-remote', url, '--header', 'Authorization:${INVENTOROS_AUTH}']);
    assert.deepEqual(desktop.env, { INVENTOROS_AUTH: 'Bearer 1|secret' });
});

test('the bridge is allowed plain http only for an http address', () => {
    const args = (address) => JSON.parse(mcpClientConfigs(address, 't').claudeDesktop).mcpServers.inventoros.args;
    assert.ok(args('http://localhost:8080/mcp').includes('--allow-http'));
    assert.ok(!args(url).includes('--allow-http'));
});
