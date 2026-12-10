// © 2026 Mark Kats. Все права защищены. Копирование и переработка запрещены.

export const MCP_API_ACCESS_MANIFEST = Object.freeze({
	module_id: 'transport-mcp',
	secondary_module_id: 'transport-api',
	contract_version: 'v1',
	owned_data: Object.freeze([
		'mcp_access_tokens',
		'mcp_oauth_connections',
		'mcp_catalog_projection',
		'api_openapi_schema_view',
	]),
	public_routes: Object.freeze([
		'/mcp/access',
		'/api/docs',
		'/api/docs/openapi.json',
	]),
	api_operations: Object.freeze([
		'mcp.access.show',
		'mcp.access.runtime_config',
		'mcp.access.logo',
		'mcp.access.tokens.create',
		'mcp.access.tokens.rename',
		'mcp.access.tokens.revoke',
		'mcp.access.oauth_connections.revoke',
		'mcp.access.diagnostics',
		'api.docs.index',
		'api.docs.schema',
	]),
	published_events: Object.freeze([
		'shd:mcp-token-created',
		'shd:mcp-token-renamed',
		'shd:mcp-token-revoked',
		'shd:mcp-oauth-revoked',
	]),
	consumed_events: Object.freeze([]),
	required_core_capabilities: Object.freeze([
		'mcp.read',
		'mcp.manage',
		'api.read',
		'auth-profile.transport.diagnostics',
	]),
	embedded_modes: Object.freeze(['mcp-access', 'api-docs']),
	runtime_processes: Object.freeze(['web']),
	compatibility_aliases: Object.freeze(['mcp-access-modal', 'api-docs']),
});

export default MCP_API_ACCESS_MANIFEST;
