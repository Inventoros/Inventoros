// What to paste into each MCP client to reach this server with a token. The
// same instructions are in docs/site/sections/mcp-server.md.
export function mcpClientConfigs(url, token) {
    const authorization = `Bearer ${token}`;
    const json = (server) => JSON.stringify({ mcpServers: { inventoros: server } }, null, 2);

    return {
        claudeCode: `claude mcp add --transport http inventoros ${url} --header "Authorization: ${authorization}"`,
        // Its config file starts local servers, so mcp-remote bridges to this one.
        claudeDesktop: json({
            command: 'npx',
            args: ['-y', 'mcp-remote', url, '--header', 'Authorization:${INVENTOROS_AUTH}', ...(url.startsWith('http://') ? ['--allow-http'] : [])],
            env: { INVENTOROS_AUTH: authorization },
        }),
        cursor: json({ url, headers: { Authorization: authorization } }),
        other: `${url}\nAuthorization: ${authorization}`,
    };
}
