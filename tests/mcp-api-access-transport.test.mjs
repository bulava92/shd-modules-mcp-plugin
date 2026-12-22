import assert from 'node:assert/strict';
import { register } from 'node:module';
import test from 'node:test';

const vueStubSource = `
export function ref(initial) {
	return { value: initial };
}
export function reactive(target) {
	return target;
}
export function computed(getter) {
	return {
		get value() {
			return getter();
		},
	};
}
`;

register(
	'data:text/javascript,' + encodeURIComponent(`
		export async function resolve(specifier, context, nextResolve) {
			if (specifier === 'vue') {
				return {
					shortCircuit: true,
					url: 'data:text/javascript,' + ${JSON.stringify(encodeURIComponent(vueStubSource))},
				};
			}
			return nextResolve(specifier, context);
		}
	`)
);

const { createMcpApiAccessApi } = await import('../web/mcp-api-access/api/mcpApiAccessApi.js');
const { createMcpApiAccessStore } = await import('../web/mcp-api-access/store/useMcpApiAccessStore.js');

test('requestJson enforces timeoutMs during body read', async () => {
	const api = createMcpApiAccessApi({
		timeoutMs: 30,
		fetchImpl: async () => ({
			ok: true,
			status: 200,
			text: () => new Promise(() => {}),
		}),
	});

	await assert.rejects(
		() => api.createToken('/mcp/access/tokens', 'slow-body'),
		(err) => err?.kind === 'timeout' && err?.timeout === true
	);
});

test('requestJson forwards external abort during body read', async () => {
	const controller = new AbortController();
	const api = createMcpApiAccessApi({
		timeoutMs: 5000,
		fetchImpl: async () => {
			setTimeout(() => controller.abort(), 15);
			return {
				ok: true,
				status: 200,
				text: () => new Promise(() => {}),
			};
		},
	});

	await assert.rejects(
		() => api.fetchAccess('/mcp/access', { signal: controller.signal }),
		(err) => err?.kind === 'aborted' && err?.aborted === true
	);
});

test('requestJson rejects empty, malformed, and non-object 2xx bodies', async () => {
	for (const body of ['', '   ', '<html>login</html>', '[]', '"ok"']) {
		const api = createMcpApiAccessApi({
			fetchImpl: async () => ({
				ok: true,
				status: 200,
				text: async () => body,
			}),
		});

		await assert.rejects(
			() => api.createToken('/mcp/access/tokens', 'bad-2xx'),
			(err) => err?.kind === 'invalid_response' && err?.status === 200
		);
	}
});

test('requestJson still maps empty non-2xx responses to HTTP status error', async () => {
	const api = createMcpApiAccessApi({
		fetchImpl: async () => ({
			ok: false,
			status: 503,
			text: async () => '',
		}),
	});

	await assert.rejects(
		() => api.fetchAccess('/mcp/access'),
		(err) => err?.kind === 'service_unavailable' && err?.status === 503
	);
});

function createTestStore(fetchImpl) {
	const notifications = [];
	const store = createMcpApiAccessStore(
		{
			mode: 'mcp-access',
			permissions: { mcp_read: true, mcp_manage: true, create: true, update: true, revoke: true },
			urls: {
				access: '/mcp/access',
				token_create: '/mcp/access/tokens',
				token_revoke_template: '/mcp/access/tokens/__TOKEN__',
				oauth_revoke_template: '/mcp/access/oauth-connections/__CONNECTION__',
			},
			oauth_connections: [{ key: 'gitea', status: 'active' }],
		},
		{
			fetchImpl,
			notify: (message, type) => notifications.push({ message, type }),
			t: (key, fallback) => fallback || key,
		}
	);
	store.tokens.value = [{ id: 10, name: 'dev', status: 'active' }];
	store.selectedDiagnosticTokenId.value = 10;
	return { store, notifications };
}

test('store.createToken rejects unconfirmed payload without mutating state', async () => {
	const { store, notifications } = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ item: { id: 11, name: 'no-secret', status: 'active' } }),
	}));

	await assert.rejects(
		() => store.createToken('no-secret'),
		(err) => err?.kind === 'invalid_response'
	);
	assert.equal(store.tokens.value.length, 1);
	assert.equal(store.createdTokenSecret.value, null);
	assert.equal(store.createdTokenItem.value, null);
	assert.equal(notifications.at(-1)?.type, 'error');
});

test('store.createToken updates state when item and token are returned', async () => {
	const { store, notifications } = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({
			item: { id: 11, name: 'new-token', status: 'active', prefix: 'shd_' },
			token: 'shd_secret_value',
		}),
	}));

	await store.createToken('new-token');
	assert.equal(store.tokens.value[0].id, 11);
	assert.equal(store.createdTokenSecret.value, 'shd_secret_value');
	assert.equal(store.selectedDiagnosticTokenId.value, 11);
	assert.equal(notifications.at(-1)?.type, 'success');
});

test('store.confirmRevoke rejects unconfirmed token and oauth revoke payloads', async () => {
	const { store, notifications } = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ item: { id: 10, status: 'active' } }),
	}));

	store.openRevokeDialog({ kind: 'token', id: 10, name: 'dev' });
	await assert.rejects(
		() => store.confirmRevoke(),
		(err) => err?.kind === 'invalid_response'
	);
	assert.equal(store.tokens.value[0].status, 'active');
	assert.equal(store.selectedDiagnosticTokenId.value, 10);
	assert.ok(store.revokeTarget.value);
	assert.equal(notifications.at(-1)?.type, 'error');

	const tokenMissingStatus = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ item: { id: 10, name: 'dev' } }),
	}));
	tokenMissingStatus.store.openRevokeDialog({ kind: 'token', id: 10, name: 'dev' });
	await assert.rejects(
		() => tokenMissingStatus.store.confirmRevoke(),
		(err) => err?.kind === 'invalid_response'
	);
	assert.equal(tokenMissingStatus.store.tokens.value[0].status, 'active');

	const oauthSetup = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ message: 'ignored without confirmation' }),
	}));
	oauthSetup.store.openRevokeDialog({ kind: 'oauth', id: 'gitea', name: 'Gitea' });
	await assert.rejects(
		() => oauthSetup.store.confirmRevoke(),
		(err) => err?.kind === 'invalid_response'
	);
	assert.equal(oauthSetup.store.oauthConnections.value[0].status, 'active');
	assert.ok(oauthSetup.store.revokeTarget.value);
});

test('store.confirmRevoke updates state on confirmed token and oauth revoke', async () => {
	const tokenSetup = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ item: { id: 10, name: 'dev', status: 'revoked' } }),
	}));
	tokenSetup.store.openRevokeDialog({ kind: 'token', id: 10, name: 'dev' });
	await tokenSetup.store.confirmRevoke();
	assert.equal(tokenSetup.store.tokens.value[0].status, 'revoked');
	assert.equal(tokenSetup.store.selectedDiagnosticTokenId.value, null);
	assert.equal(tokenSetup.store.revokeTarget.value, null);
	assert.equal(tokenSetup.notifications.at(-1)?.type, 'success');

	const stringTokenSetup = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ success: true, item: { id: 'tok_uuid_1', name: 'ci', status: 'revoked' } }),
	}));
	stringTokenSetup.store.tokens.value = [{ id: 'tok_uuid_1', name: 'ci', status: 'active' }];
	stringTokenSetup.store.selectedDiagnosticTokenId.value = 'tok_uuid_1';
	stringTokenSetup.store.openRevokeDialog({ kind: 'token', id: 'tok_uuid_1', name: 'ci' });
	await stringTokenSetup.store.confirmRevoke();
	assert.equal(stringTokenSetup.store.tokens.value[0].status, 'revoked');
	assert.equal(stringTokenSetup.store.selectedDiagnosticTokenId.value, null);
	assert.equal(stringTokenSetup.store.revokeTarget.value, null);

	const oauthSetup = createTestStore(async () => ({
		ok: true,
		status: 200,
		text: async () => JSON.stringify({ success: true, message: 'Revoked' }),
	}));
	oauthSetup.store.openRevokeDialog({ kind: 'oauth', id: 'gitea', name: 'Gitea' });
	await oauthSetup.store.confirmRevoke();
	assert.equal(oauthSetup.store.oauthConnections.value[0].status, 'revoked');
	assert.equal(oauthSetup.store.revokeTarget.value, null);
	assert.equal(oauthSetup.notifications.at(-1)?.type, 'success');
});

test('api.fetchTokens requests section=tokens dependency endpoint', async () => {
	const requestedUrls = [];
	const api = createMcpApiAccessApi({
		fetchImpl: async (url) => {
			requestedUrls.push(url);
			return {
				ok: true,
				status: 200,
				text: async () => JSON.stringify({ success: true, tokens: [], tokens_error: null }),
			};
		},
	});

	await api.fetchTokens('/mcp/access');
	await api.fetchTokens('/mcp/access?format=json');
	assert.deepEqual(requestedUrls, ['/mcp/access?section=tokens', '/mcp/access?format=json&section=tokens']);
});

test('store isolates token list errors, retains valid catalog, and retries only tokens dependency', async () => {
	const requestedUrls = [];
	const notifications = [];
	let mode = 'recover';

	const store = createMcpApiAccessStore(
		{
			mode: 'mcp-access',
			permissions: { mcp_read: true, mcp_manage: true, create: true, update: true, revoke: true },
			urls: { access: '/mcp/access', token_create: '/mcp/access/tokens' },
			initial: {
				success: true,
				endpoint: 'https://tun.shd.guru/dev/mcp',
				module_endpoints: { tasks: 'https://tun.shd.guru/dev/tasks/mcp' },
				capabilities: { modules: ['tasks'], tools_count: 3, tool_groups: { tasks: ['a', 'b', 'c'] }, resources_count: 0, resources: [], prompts_count: 0, prompts: [] },
				tokens: [],
				tokens_error: {
					code: 'mcp_tokens_unavailable',
					kind: 'service_unavailable',
					status: 503,
					message: 'Tokens unavailable',
					retryable: true,
				},
			},
		},
		{
			fetchImpl: async (url) => {
				requestedUrls.push(url);
				if (mode === 'forbidden') {
					return {
						ok: false,
						status: 403,
						text: async () => JSON.stringify({
							success: false,
							error: { code: 'mcp_tokens_forbidden', message: 'Forbidden' },
						}),
					};
				}
				return {
					ok: true,
					status: 200,
					text: async () => JSON.stringify({
						success: true,
						tokens: [{ id: 'tok_mcp_9', name: 'CLI', status: 'active', prefix: 'shd_' }],
						tokens_error: null,
					}),
				};
			},
			notify: (message, type) => notifications.push({ message, type }),
			t: (key, fallback) => fallback || key,
		}
	);

	assert.equal(store.hasLoaded.value, true);
	assert.equal(store.endpoint.value, 'https://tun.shd.guru/dev/mcp');
	assert.deepEqual(store.capabilities.modules, ['tasks']);
	assert.equal(store.error.value, null);
	assert.equal(store.tokensError.value?.kind, 'service_unavailable');
	assert.equal(store.tokensError.value?.retryable, true);

	await store.refreshTokens();
	assert.deepEqual(requestedUrls, ['/mcp/access?section=tokens']);
	assert.equal(store.tokensError.value, null);
	assert.equal(store.tokens.value.length, 1);
	assert.equal(store.tokens.value[0].id, 'tok_mcp_9');
	assert.deepEqual(store.capabilities.modules, ['tasks']);

	mode = 'forbidden';
	await store.refreshTokens();
	assert.equal(store.tokensError.value?.kind, 'forbidden');
	assert.equal(store.tokensError.value?.status, 403);
	assert.equal(store.tokensError.value?.retryable, false);
	assert.deepEqual(store.capabilities.modules, ['tasks']);
	assert.equal(store.error.value, null);
	assert.equal(notifications.at(-1)?.type, 'error');
});
