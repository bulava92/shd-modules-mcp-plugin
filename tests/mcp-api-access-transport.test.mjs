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
	assert.equal(store.selectedDiagnosticTokenId.value, '11');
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
		text: async () => JSON.stringify({ success: true, key: 'gitea', revoked_tokens: 1, consumed_codes: 0, message: 'Revoked' }),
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
			return { ok: true, status: 200, text: async () => JSON.stringify({ success: true, tokens: [], tokens_error: null }) };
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
				tokens_error: { code: 'mcp_tokens_unavailable', kind: 'service_unavailable', status: 503, message: 'Tokens unavailable', retryable: true },
			},
		},
		{
			fetchImpl: async (url) => {
				requestedUrls.push(url);
				return mode === 'forbidden'
					? { ok: false, status: 403, text: async () => JSON.stringify({ success: false, error: { code: 'mcp_tokens_forbidden', message: 'Forbidden' } }) }
					: { ok: true, status: 200, text: async () => JSON.stringify({ success: true, tokens: [{ id: 'tok_mcp_9', name: 'CLI', status: 'active', prefix: 'shd_' }], tokens_error: null }) };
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
	assert.equal(store.tokens.value[0]?.id, 'tok_mcp_9');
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

test('resource selection and generated bearer config use one live URL', async () => {
	const { store } = createTestStore(async () => ({ok:true,status:200,text:async()=>JSON.stringify({ endpoint:'https://tenant.test/mcp', module_endpoints:{}, oauth_connections:[] })}));
	store.endpoint.value='https://tenant.test/mcp';
	store.moduleEndpoints.value={tasks:'https://tenant.test/tasks/mcp'};
	store.selectEndpoint(store.endpointEntries.value.find(e=>e.key==='tasks'));
	for (const config of store.clientConfigs.value) {
		assert.ok(config.text.includes('/tasks/mcp'));
		assert.ok(config.text.includes('Authorization'));
		assert.ok(config.text.includes('Bearer <MCP_TOKEN>'));
		assert.ok(!config.text.includes('X-System-Data-Token'));
	}
	await store.refreshAccess();
	assert.equal(store.selectedEndpointKey.value,'');
	assert.ok(store.clientConfigs.value.every(c=>!c.text.includes('/tasks/mcp')));
	assert.deepEqual(store.oauthConnections.value,[]);
});

test('latest refresh alone owns permissions/catalog/loading and failed refresh disables mutations', async () => {
	const pending = [];
	const store=createMcpApiAccessStore({permissions:{mcp_read:true,mcp_manage:true},urls:{access:'/mcp'}},{api:{fetchAccess:()=>new Promise((resolve,reject)=>pending.push({resolve,reject}))},notify:()=>{}});
	const old=store.refreshAccess(),cur=store.refreshAccess();
	pending[0].resolve({endpoint:'old'}); await old;
	assert.equal(store.loading.value,true);assert.equal(store.endpoint.value,'');
	pending[1].resolve({endpoint:'new',permissions:{manage:true}});await cur;
	assert.equal(store.endpoint.value,'new');
	const fail=store.refreshAccess(); pending[2].reject(Object.assign(new Error('unavailable'),{status:503})); await fail;
	assert.equal(store.endpoint.value,'new'); assert.equal(store.permissions.create,false); assert.equal(store.error.value.status,503);
});

test('opaque diagnostic token ids remain strings and local-only status cannot become live success', async () => {
	const seen=[]; const store=createMcpApiAccessStore({permissions:{mcp_read:true,diagnostics:true},urls:{diagnostics:'/diag'},initial:{permissions:{diagnostics:true},diagnostics:['ping'],tokens:[{id:'tok_mcp_8',name:'a',status:'active'},{id:'tok_mcp_9',name:'b',status:'active'}]}},{api:{runDiagnostic:async (_u,args)=>{seen.push(args.tokenId);return{status:'internal_catalog_ok',diagnostic_scope:'internal_catalog',checks_external_ingress:false,checks_tool_invocation:false};}},notify:()=>{}});
	store.selectDiagnosticToken('tok_mcp_9');assert.equal(store.selectedDiagnosticToken.value.name,'b');
	await store.runDiagnostic('ping');assert.deepEqual(seen,['tok_mcp_9']);assert.equal(store.diagnosticResults.value[0].status,'internal_catalog_ok');
});

test('ambiguous issue reconciles list and retries the same key without re-exposing a secret', async () => {
	const keys=[];let list=0;
	const item={id:'tok_mcp_9',name:'alpha',status:'active'};
	const store=createMcpApiAccessStore({permissions:{mcp_read:true,mcp_manage:true},urls:{token_create:'/create',access:'/access'}},{api:{
		createToken:async (_url,_name,key)=>{keys.push(key);if(keys.length===1)throw Object.assign(new Error('timeout'),{kind:'timeout'});return{item,replayed:true};},
		fetchTokens:async()=>{list++;return{tokens:[item]};}
	},notify:()=>{}});
	await assert.rejects(()=>store.createToken('alpha'));
	await store.createToken('alpha');assert.equal(keys[0],keys[1]);assert.ok(keys[0]);assert.equal(list,1);assert.equal(store.tokens.value.length,1);assert.equal(store.createdTokenSecret.value,null);
});

test('leave discards late one-time issuance across shell context changes', async () => {
	let finish;
	const store=createMcpApiAccessStore({permissions:{mcp_read:true,mcp_manage:true},urls:{token_create:'/create'}},{api:{createToken:()=>new Promise(r=>{finish=r;})},notify:()=>{}});
	const issued=store.createToken('alpha');store.dispose();finish({item:{id:'tok_mcp_9',status:'active'},token:'fixture-once'});await issued;
	assert.equal(store.createdTokenSecret.value,null);assert.equal(store.tokens.value.length,0);
});

test('lost authorization clears previous scope including connection metadata', async () => {
	const store=createMcpApiAccessStore({permissions:{mcp_read:true,mcp_manage:true},initial:{endpoint:'https://one.test/mcp',oauth_connections:[{key:'fixture'}],tokens:[{id:'tok_mcp_9'}],capabilities:{modules:['tasks']}}},{api:{fetchAccess:()=>Promise.reject(Object.assign(new Error('forbidden'),{status:403}))},notify:()=>{}});
	await store.refreshAccess();
	assert.equal(store.permissions.mcp_read,false);assert.deepEqual(store.oauthConnections.value,[]);assert.deepEqual(store.tokens.value,[]);assert.deepEqual(store.clientConfigs.value,[]);
});

test('P06: refreshAccess with tokens_error preserves previous tokens list instead of wiping to empty', async () => {
	let calls = 0;
	const store = createMcpApiAccessStore(
		{
			mode: 'mcp-access',
			permissions: { mcp_read: true, mcp_manage: true, create: true, update: true, revoke: true },
			urls: { access: '/mcp/access', token_create: '/mcp/access/tokens' },
			initial: {
				success: true,
				endpoint: 'https://tun.shd.guru/dev/mcp',
				module_endpoints: { tasks: 'https://tun.shd.guru/dev/tasks/mcp' },
				capabilities: { modules: ['tasks'], tools_count: 1, tool_groups: { tasks: ['a'] }, resources_count: 0, resources: [], prompts_count: 0, prompts: [] },
				tokens: [{ id: 'tok_mcp_1', name: 'Existing', status: 'active', prefix: 'shd_mcp_1' }],
				tokens_error: null,
			},
		},
		{
			fetchImpl: async () => {
				calls += 1;
				return {
					ok: true,
					status: 200,
					text: async () => JSON.stringify({
						success: true,
						endpoint: 'https://tun.shd.guru/dev/mcp',
						module_endpoints: { tasks: 'https://tun.shd.guru/dev/tasks/mcp' },
						capabilities: { modules: ['tasks'], tools_count: 1, tool_groups: { tasks: ['a'] }, resources_count: 0, resources: [], prompts_count: 0, prompts: [] },
						tokens: [],
						tokens_error: { code: 'mcp_tokens_unavailable', kind: 'service_unavailable', status: 503, message: 'Tokens unavailable', retryable: true },
					}),
				};
			},
			notify: () => {},
			t: (key, fallback) => fallback || key,
		}
	);
	assert.equal(store.tokens.value.length, 1);
	await store.refreshAccess();
	assert.equal(calls, 1);
	assert.equal(store.tokens.value.length, 1);
	assert.equal(store.tokens.value[0].id, 'tok_mcp_1');
	assert.equal(store.tokensError.value?.code, 'mcp_tokens_unavailable');
});
