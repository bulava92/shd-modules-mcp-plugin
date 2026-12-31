// © 2026 Mark Kats. Все права защищены. Копирование и переработка запрещены.

import { computed, reactive, ref } from 'vue';
import { createMcpApiAccessApi, createTransportError } from '../api/mcpApiAccessApi.js';

export const EXTERNAL_MODULE_KEYS = Object.freeze(['gitea', 'zulip', 'dashboards']);

const EXTERNAL_MODULE_SET = new Set(EXTERNAL_MODULE_KEYS);

const ENDPOINT_DESCRIPTION_KEYS = Object.freeze({
	blog: 'Mcp_Endpoint_Description_Blog',
	'transport-and-admin': 'Mcp_Endpoint_Description_TransportAdmin',
	'auth-profile': 'Mcp_Endpoint_Description_AuthProfile',
	organizations: 'Mcp_Endpoint_Description_Organizations',
	agents: 'Mcp_Endpoint_Description_Agents',
	'controller-integrations': 'Mcp_Endpoint_Description_ControllerIntegrations',
	'system-base': 'Mcp_Endpoint_Description_SystemBase',
	airbase: 'Mcp_Endpoint_Description_AirBase',
	discussions: 'Mcp_Endpoint_Description_Discussions',
	notes: 'Mcp_Endpoint_Description_Notes',
	knowledge: 'Mcp_Endpoint_Description_Knowledge',
	notifications: 'Mcp_Endpoint_Description_Notifications',
	tasks: 'Mcp_Endpoint_Description_Tasks',
	proposal: 'Mcp_Endpoint_Description_Proposal',
	scheduling: 'Mcp_Endpoint_Description_Scheduling',
	calendar: 'Mcp_Endpoint_Description_Calendar',
	finance: 'Mcp_Endpoint_Description_Finance',
	documents: 'Mcp_Endpoint_Description_Documents',
	'short-links': 'Mcp_Endpoint_Description_ShortLinks',
	inventory: 'Mcp_Endpoint_Description_Inventory',
	crm: 'Mcp_Endpoint_Description_Crm',
	quizzes: 'Mcp_Endpoint_Description_Quizzes',
	'tech-specs': 'Mcp_Endpoint_Description_TechSpecs',
	export: 'Mcp_Endpoint_Description_Export',
	transcription: 'Mcp_Endpoint_Description_Transcription',
	commissioning: 'Mcp_Endpoint_Description_Commissioning',
	procurement: 'Mcp_Endpoint_Description_Procurement',
	training: 'Mcp_Endpoint_Description_Training',
	'installed-assets': 'Mcp_Endpoint_Description_InstalledAssets',
	'service-desk': 'Mcp_Endpoint_Description_ServiceDesk',
	'status-page': 'Mcp_Endpoint_Description_StatusPage',
	gitea: 'Mcp_Endpoint_Description_Gitea',
	zulip: 'Mcp_Endpoint_Description_Zulip',
	dashboards: 'Mcp_Endpoint_Description_Dashboards',
	'projects-core': 'Mcp_Endpoint_Description_ProjectsCore',
	'project-edit': 'Mcp_Endpoint_Description_ProjectEdit',
	'repository-code': 'Mcp_Endpoint_Description_RepositoryCode',
	files: 'Mcp_Endpoint_Description_Files',
	services: 'Mcp_Endpoint_Description_Services',
	realtime: 'Mcp_Endpoint_Description_Realtime',
	shared: 'Mcp_Endpoint_Description_Shared',
	alice: 'Mcp_Endpoint_Description_Alice',
	homekit: 'Mcp_Endpoint_Description_HomeKit',
	stations: 'Mcp_Endpoint_Description_Stations',
	'voice-agent': 'Mcp_Endpoint_Description_VoiceAgent',
	'home-app': 'Mcp_Endpoint_Description_HomeApp',
	'analytics-hub': 'Mcp_Endpoint_Description_AnalyticsHub',
	automation: 'Mcp_Endpoint_Description_Automation',
	estimates: 'Mcp_Endpoint_Description_Estimates',
	hr: 'Mcp_Endpoint_Description_Hr',
	'time-tracking': 'Mcp_Endpoint_Description_TimeTracking',
	'logical-schemes': 'Mcp_Endpoint_Description_LogicalSchemes',
	stickers: 'Mcp_Endpoint_Description_Stickers',
});

function defaultTranslate(key, fallback = '') {
	if (typeof window !== 'undefined' && typeof window.t === 'function') {
		const translated = window.t(key);
		if (translated && translated !== key) return translated;
	}
	return fallback || key;
}

function interpolate(text, variables = {}) {
	return Object.entries(variables).reduce(
		(acc, [key, value]) => acc.replaceAll(`{${key}}`, String(value ?? '')),
		String(text ?? '')
	);
}

function defaultNotify(message, type = 'info') {
	if (!message) return;
	if (typeof window !== 'undefined' && window.SHDCore?.notify?.show) {
		window.SHDCore.notify.show(message, type);
	}
}

export function createMcpApiAccessStore(initialBootstrap = {}, options = {}) {
	const t = options.t || defaultTranslate;
	const notify = options.notify || defaultNotify;
	const api = options.api || createMcpApiAccessApi({
		fetchImpl: options.fetchImpl,
		timeoutMs: options.timeoutMs,
		t,
		getCsrfToken: options.getCsrfToken,
		isOnline: options.isOnline,
	});

	let activeRefreshController = null;
	let activeTokensRefreshController = null;
	let oauthController = null;
	let disposed = false;
	let contextKey = null;
	let createAttempt = null;
	const oauthPage = ref(1);
	const oauthHasMore = ref(false);
	const oauthBusy = ref(false);
	const oauthError = ref(null);

	const mode = ref(initialBootstrap?.mode === 'api-docs' ? 'api-docs' : 'mcp-access');
	const activeTab = ref('connection');
	const activeCapKind = ref('tools');
	const endpointSearch = ref('');
	const capSearch = ref('');

	const permissions = reactive({
		mcp_read: Boolean(initialBootstrap?.permissions?.mcp_read),
		mcp_manage: Boolean(initialBootstrap?.permissions?.mcp_manage),
		create: Boolean(initialBootstrap?.permissions?.create ?? initialBootstrap?.permissions?.mcp_manage),
		update: Boolean(initialBootstrap?.permissions?.update ?? initialBootstrap?.permissions?.mcp_manage),
		revoke: Boolean(initialBootstrap?.permissions?.revoke ?? initialBootstrap?.permissions?.mcp_manage),
		diagnostics: Boolean(initialBootstrap?.permissions?.diagnostics),
		api_read: Boolean(initialBootstrap?.permissions?.api_read),
	});

	const urls = reactive({
		access: initialBootstrap?.urls?.access || '/mcp/access',
		runtime_config: initialBootstrap?.urls?.runtime_config || '/mcp/access/runtime-config',
		logo_download: initialBootstrap?.urls?.logo_download || '/mcp/access/logo',
		token_create: initialBootstrap?.urls?.token_create || null,
		token_rename_template: initialBootstrap?.urls?.token_rename_template || null,
		token_revoke_template: initialBootstrap?.urls?.token_revoke_template || null,
		oauth_revoke_template: initialBootstrap?.urls?.oauth_revoke_template || null,
		diagnostics: initialBootstrap?.urls?.diagnostics || null,
		api_docs: initialBootstrap?.urls?.api_docs || null,
		api_schema: initialBootstrap?.urls?.api_schema || null,
		mcp_access: initialBootstrap?.urls?.mcp_access || null,
		plugin_repo: initialBootstrap?.urls?.plugin_repo || 'https://github.com/bulava92/shd-mcp-plugin',
	});

	const apiDocs = reactive({
		version: String(initialBootstrap?.api_docs?.version || '1.0.0'),
		oasLabel: String(initialBootstrap?.api_docs?.oas_label || 'OAS 3.0'),
		schemaUrl: String(initialBootstrap?.api_docs?.schema_url || urls.api_schema || '/api/docs/openapi.json'),
		introHtml: String(initialBootstrap?.api_docs?.intro_html || ''),
	});

	const organization = reactive({
		name: '',
		logo_download_url: urls.logo_download,
	});

	const endpoint = ref('');
	const selectedEndpointKey = ref('');
	const moduleEndpoints = ref({});
	const moduleLabels = ref({});

	const server = reactive({
		name: '',
		version: '',
		protocol: '',
		compatible_protocols: [],
	});

	const transport = reactive({
		type: '',
		sessions: false,
		sse: false,
		protocol_header: '',
	});

	const authMethods = ref([]);
	const oauthMeta = reactive({
		authorization_server_metadata: '',
		protected_resource_metadata: '',
	});

	const tokens = ref([]);
	const oauthConnections = ref(Array.isArray(initialBootstrap?.oauth_connections) ? [...initialBootstrap.oauth_connections] : []);
	const capabilities = reactive({
		modules: [],
		tools_count: 0,
		tool_groups: {},
		module_capabilities: {},
		resources_count: 0,
		resources: [],
		prompts_count: 0,
		prompts: [],
	});
	const allowlistedDiagnostics = ref([]);

	const selectedDiagnosticTokenId = ref(null);
	const diagnosticResults = ref([]);

	const loading = ref(false);
	const tokensLoading = ref(false);
	const hasLoaded = ref(false);
	const error = ref(null);
	const tokensError = ref(null);
	const pendingKeys = reactive(new Set());

	// Strictly ephemeral in-memory dialog state.
	// One-time token secret is kept strictly in memory and never persisted to browser storage or URL.
	const createDialogOpen = ref(false);
	const createdTokenSecret = ref(null);
	const createdTokenItem = ref(null);
	const revokeTarget = ref(null);

	function applyAccessPayload(payload) {
		if (!payload || typeof payload !== 'object') return;

		if (payload.actor_id != null && payload.organization_id != null) {
			const next = `${payload.actor_id}:${payload.organization_id}`;
			if (contextKey !== null && contextKey !== next) {
				dispose();
				if (typeof window !== 'undefined') window.location.reload();
				return;
			}
			contextKey = next;
		}
		if (payload.permissions && typeof payload.permissions === 'object') {
			permissions.mcp_read = Boolean(payload.permissions.read ?? permissions.mcp_read);
			permissions.mcp_manage = Boolean(payload.permissions.manage ?? permissions.mcp_manage);
			permissions.create = Boolean(payload.permissions.create ?? permissions.mcp_manage);
			permissions.update = Boolean(payload.permissions.update ?? permissions.mcp_manage);
			permissions.revoke = Boolean(payload.permissions.revoke ?? permissions.mcp_manage);
		}

		endpoint.value = String(payload.endpoint || '');
		organization.name = String(payload.organization?.name || '');
		organization.logo_download_url = String(payload.organization?.logo_download_url || urls.logo_download || '');

		moduleEndpoints.value = payload.module_endpoints && typeof payload.module_endpoints === 'object'
			? { ...payload.module_endpoints }
			: {};
		if (selectedEndpointKey.value && !Object.hasOwn(moduleEndpoints.value, selectedEndpointKey.value)) selectedEndpointKey.value = '';
		if ('oauth_connections' in payload || payload.oauth_error) applyOauthPage(payload);
		moduleLabels.value = payload.module_labels && typeof payload.module_labels === 'object'
			? { ...payload.module_labels }
			: {};

		if (payload.server && typeof payload.server === 'object') {
			server.name = String(payload.server.name || '');
			server.version = String(payload.server.version || '');
			server.protocol = String(payload.server.protocol || '');
			server.compatible_protocols = Array.isArray(payload.server.compatible_protocols)
				? [...payload.server.compatible_protocols]
				: [];
		}

		if (payload.transport && typeof payload.transport === 'object') {
			transport.type = String(payload.transport.type || '');
			transport.sessions = Boolean(payload.transport.sessions);
			transport.sse = Boolean(payload.transport.sse);
			transport.protocol_header = String(payload.transport.protocol_header || '');
		}

		authMethods.value = Array.isArray(payload.auth_methods) ? [...payload.auth_methods] : [];

		if (payload.oauth && typeof payload.oauth === 'object') {
			oauthMeta.authorization_server_metadata = String(payload.oauth.authorization_server_metadata || '');
			oauthMeta.protected_resource_metadata = String(payload.oauth.protected_resource_metadata || '');
		}

		applyTokensPayload(payload);

		if (payload.capabilities && typeof payload.capabilities === 'object') {
			capabilities.modules = Array.isArray(payload.capabilities.modules) ? [...payload.capabilities.modules] : [];
			capabilities.tools_count = Number(payload.capabilities.tools_count || 0);
			capabilities.tool_groups = payload.capabilities.tool_groups && typeof payload.capabilities.tool_groups === 'object'
				? { ...payload.capabilities.tool_groups }
				: {};
			capabilities.module_capabilities = payload.capabilities.module_capabilities && typeof payload.capabilities.module_capabilities === 'object'
				? { ...payload.capabilities.module_capabilities }
				: {};
			capabilities.resources_count = Number(payload.capabilities.resources_count || 0);
			capabilities.resources = Array.isArray(payload.capabilities.resources) ? [...payload.capabilities.resources] : [];
			capabilities.prompts_count = Number(payload.capabilities.prompts_count || 0);
			capabilities.prompts = Array.isArray(payload.capabilities.prompts) ? [...payload.capabilities.prompts] : [];
		}

		allowlistedDiagnostics.value = Array.isArray(payload.diagnostics)
			? payload.diagnostics.map((action) => String(action))
			: [];
		if (payload.permissions && typeof payload.permissions === 'object' && 'diagnostics' in payload.permissions) {
			permissions.diagnostics = Boolean(payload.permissions.diagnostics);
		} else {
			permissions.diagnostics = permissions.diagnostics || allowlistedDiagnostics.value.length > 0;
		}
		hasLoaded.value = true;
	}

	if (initialBootstrap?.initial) {
		applyAccessPayload(initialBootstrap.initial);
	}
	if (initialBootstrap?.catalog_error) {
		error.value = {
			status: 503,
			kind: 'service_unavailable',
			code: String(initialBootstrap.catalog_error.code || 'mcp_catalog_unavailable'),
			message: String(initialBootstrap.catalog_error.message || t('Mcp_Catalog_Unavailable')),
		};
	}

	function moduleLabel(moduleKey) {
		return moduleLabels.value[moduleKey] || String(moduleKey || '');
	}

	function isPending(key) {
		return pendingKeys.has(key);
	}

	const endpointEntries = computed(() => {
		if (!endpoint.value && Object.keys(moduleEndpoints.value).length === 0) {
			return [];
		}
		const modules = Object.entries(moduleEndpoints.value).map(([moduleKey, url]) => ({
			key: moduleKey,
			label: moduleLabel(moduleKey),
			url: String(url || ''),
			external: EXTERNAL_MODULE_SET.has(moduleKey),
		}));
		modules.sort(
			(left, right) =>
				left.label.localeCompare(right.label, undefined, { sensitivity: 'base' }) ||
				left.key.localeCompare(right.key)
		);

		const allEntries = endpoint.value
			? [{ key: '', label: t('Mcp_Endpoint_Full', 'All modules'), url: endpoint.value, external: false }, ...modules]
			: modules;

		return allEntries.map((item) => {
			const descKey = item.key === ''
				? 'Mcp_Endpoint_Full_Description'
				: (ENDPOINT_DESCRIPTION_KEYS[item.key] || 'Mcp_Endpoint_Module_Description');
			const organizationName = organization.name.trim();
			return {
				...item,
				displayName: organizationName ? `${organizationName} [${item.label}]` : item.label,
				description: interpolate(t(descKey), { module: item.label }),
			};
		});
	});

	const selectedEndpointEntry = computed(() => {
		const entries = endpointEntries.value;
		if (!entries.length) return null;
		return (
			entries.find((item) => item.key === selectedEndpointKey.value) ||
			entries[0]
		);
	});

	const filteredEndpoints = computed(() => {
		const query = endpointSearch.value.trim().toLowerCase();
		const matches = (item) =>
			!query ||
			item.label.toLowerCase().includes(query) ||
			item.key.toLowerCase().includes(query) ||
			item.url.toLowerCase().includes(query);

		const list = endpointEntries.value.filter(matches);
		return {
			full: list.filter((item) => item.key === ''),
			internal: list.filter((item) => item.key !== '' && !item.external),
			external: list.filter((item) => item.external),
			total: list.length,
		};
	});

	const clientConfigs = computed(() => {
		const targetEndpoint = selectedEndpointEntry.value?.url;
		if (!targetEndpoint) return [];
		const placeholderToken = '<MCP_TOKEN>';
		return [
			{
				id: 'codex',
				name: 'Codex',
				text: `[mcp_servers.shd]\nurl = "${targetEndpoint}"\nhttp_headers = { Authorization = "Bearer ${placeholderToken}" }`,
			},
			{
				id: 'claude-desktop',
				name: 'Claude Desktop',
				text: JSON.stringify(
					{ mcpServers: { shd: { url: targetEndpoint, headers: { Authorization: `Bearer ${placeholderToken}` } } } },
					null,
					2
				),
			},
			{
				id: 'cursor-cline',
				name: 'Cursor / Cline',
				text: JSON.stringify(
					{ mcpServers: { shd: { url: targetEndpoint, headers: { Authorization: `Bearer ${placeholderToken}` } } } },
					null,
					2
				),
			},
		];
	});

	const filteredToolGroups = computed(() => {
		const query = capSearch.value.trim().toLowerCase();
		const entries = Object.entries(capabilities.tool_groups || {})
			.map(([name, tools]) => {
				const list = Array.isArray(tools) ? tools : [];
				if (!list.length) return null;
				const label = moduleLabel(name);
				if (!query) {
					return { name, label, tools: list, total: list.length, external: EXTERNAL_MODULE_SET.has(name) };
				}
				if (label.toLowerCase().includes(query) || name.toLowerCase().includes(query)) {
					return { name, label, tools: list, total: list.length, external: EXTERNAL_MODULE_SET.has(name) };
				}
				const matched = list.filter((tool) => String(tool).toLowerCase().includes(query));
				if (!matched.length) return null;
				return { name, label, tools: matched, total: list.length, external: EXTERNAL_MODULE_SET.has(name) };
			})
			.filter(Boolean)
			.sort(
				(left, right) =>
					left.label.localeCompare(right.label, undefined, { sensitivity: 'base' }) ||
					left.name.localeCompare(right.name)
			);

		return {
			internal: entries.filter((item) => !item.external),
			external: entries.filter((item) => item.external),
			total: entries.length,
		};
	});

	const filteredResources = computed(() => {
		const query = capSearch.value.trim().toLowerCase();
		const list = Array.isArray(capabilities.resources) ? capabilities.resources : [];
		return query ? list.filter((item) => String(item).toLowerCase().includes(query)) : list;
	});

	const filteredPrompts = computed(() => {
		const query = capSearch.value.trim().toLowerCase();
		const list = Array.isArray(capabilities.prompts) ? capabilities.prompts : [];
		return query ? list.filter((item) => String(item).toLowerCase().includes(query)) : list;
	});

	const activeTokens = computed(() => tokens.value.filter((item) => item.status === 'active'));

	const selectedDiagnosticToken = computed(() => {
		if (selectedDiagnosticTokenId.value === null) return null;
		return activeTokens.value.find((item) => String(item.id) === String(selectedDiagnosticTokenId.value)) || null;
	});

	function setActiveTab(tab) {
		if (!['connection', 'tokens', 'capabilities'].includes(tab)) return;
		activeTab.value = tab;
	}

	function setActiveCapKind(kind) {
		if (!['tools', 'resources', 'prompts'].includes(kind)) return;
		activeCapKind.value = kind;
	}

	function selectEndpoint(entry) {
		if (!entry || !entry.url) return;
		selectedEndpointKey.value = entry.key;
	}

	function selectDiagnosticToken(tokenId) {
		if (tokenId === null || tokenId === '' || tokenId === undefined) {
			selectedDiagnosticTokenId.value = null;
			return;
		}
		const id = String(tokenId);
		const found = activeTokens.value.find((item) => String(item.id) === id);
		if (!found) return;
		selectedDiagnosticTokenId.value = id;
	}

	function toggleDiagnosticToken(tokenId) {
		const id = String(tokenId);
		if (selectedDiagnosticTokenId.value === id) {
			selectedDiagnosticTokenId.value = null;
			return;
		}
		selectDiagnosticToken(id);
	}

	function formatDateTime(value) {
		if (!value) return '—';
		if (typeof window !== 'undefined' && window.SHDCore?.time?.formatDateTime) {
			return window.SHDCore.time.formatDateTime(value, {
				userTimezone: window.topbarData?.userTimezone || window.SHD_USER_TIMEZONE || '',
			});
		}
		return String(value);
	}

	async function copyText(text) {
		const value = String(text ?? '');
		if (!value) return false;
		try {
			if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
				await navigator.clipboard.writeText(value);
				notify(t('Common_Copied', 'Copied'), 'success');
				return true;
			}
			notify(t('Copy_Failed', 'Copy failed'), 'error');
			return false;
		} catch {
			notify(t('Copy_Failed', 'Copy failed'), 'error');
			return false;
		}
	}

	function normalizeErrorState(err) {
		return {
			status: Number(err?.status || 0),
			kind: String(err?.kind || 'error'),
			code: String(err?.code || 'error'),
			message: String(err?.message || t('Common_Error', 'Error')),
		};
	}

	function normalizeTokenErrorState(err) {
		const normalized = normalizeErrorState(err);
		return {
			...normalized,
			retryable: typeof err?.retryable === 'boolean'
				? err.retryable
				: (normalized.kind !== 'forbidden' && normalized.kind !== 'unauthorized'),
		};
	}

	function applyTokensPayload(payload) {
		const nextError = payload?.tokens_error && typeof payload.tokens_error === 'object'
			? normalizeTokenErrorState(payload.tokens_error)
			: null;
		tokensError.value = nextError;
		if (!nextError) {
			tokens.value = Array.isArray(payload?.tokens) ? payload.tokens.map((item) => ({ ...item })) : [];
		} else if (!hasLoaded.value && tokens.value.length === 0) {
			tokens.value = [];
		}
		if (selectedDiagnosticTokenId.value !== null && !tokens.value.some((item) => String(item.id) === String(selectedDiagnosticTokenId.value) && item.status === 'active')) {
			selectedDiagnosticTokenId.value = null;
		}
	}

	async function refreshTokens() {
		if (disposed || loading.value || mode.value !== 'mcp-access') return null;
		if (!permissions.mcp_read) {
			tokensError.value = normalizeTokenErrorState({ status: 403, kind: 'forbidden', code: 'mcp_tokens_forbidden', message: t('Common_AccessDenied', 'Forbidden'), retryable: false });
			return null;
		}
		activeTokensRefreshController?.abort();
		const controller = new AbortController();
		activeTokensRefreshController = controller;
		tokensLoading.value = true;

		try {
			const data = await api.fetchTokens(urls.access, { signal: controller.signal });
			if (activeTokensRefreshController !== controller) return null;
			if (!Array.isArray(data?.tokens)) throw createTransportError({ kind: 'invalid_response', message: t('Mcp_Diagnostics_InvalidResponse') });
			applyTokensPayload(data);
			return data;
		} catch (err) {
			if (err?.aborted || activeTokensRefreshController !== controller) return null;
			tokensError.value = normalizeTokenErrorState(err);
			notify(tokensError.value.message, 'error');
			return null;
		} finally {
			if (activeTokensRefreshController === controller) {
				tokensLoading.value = false;
				activeTokensRefreshController = null;
			}
		}
	}

	function applyOauthPage(payload) {
		oauthError.value = payload.oauth_error || null;
		oauthConnections.value = Array.isArray(payload.oauth_connections) ? payload.oauth_connections : [];
		oauthPage.value = Number(payload.oauth_page) || 1;
		oauthHasMore.value = Boolean(payload.oauth_has_more);
	}

	async function loadOauthPage(page) {
		if (disposed || loading.value) return;
		oauthController?.abort();
		const controller = new AbortController();
		oauthController = controller;
		oauthBusy.value = true;
		try {
			const data = await api.fetchOauthPage(urls.access, page, { signal: controller.signal });
			if (oauthController !== controller) return;
			if (!Array.isArray(data?.oauth_connections)) throw createTransportError({ kind: 'invalid_response', message: t('Mcp_Diagnostics_InvalidResponse') });
			applyOauthPage(data);
		} catch (err) {
			if (oauthController === controller && !err?.aborted) oauthError.value = normalizeErrorState(err);
		} finally {
			if (oauthController === controller) { oauthBusy.value = false; oauthController = null; }
		}
	}

	async function refreshAccess() {
		if (disposed || mode.value !== 'mcp-access') return null;
		if (!permissions.mcp_read) {
			error.value = {
				status: 403,
				kind: 'forbidden',
				code: 'forbidden',
				message: t('Common_AccessDenied', 'Forbidden'),
			};
			return null;
		}
		activeRefreshController?.abort();
		activeTokensRefreshController?.abort();
		activeTokensRefreshController = null;
		tokensLoading.value = false;
		oauthController?.abort();
		oauthController = null;
		oauthBusy.value = false;
		const controller = new AbortController();
		activeRefreshController = controller;
		loading.value = true;
		error.value = null;

		try {
			const data = await api.fetchAccess(urls.access, { signal: controller.signal });
			if (activeRefreshController !== controller) return null;
			applyAccessPayload(data);
			return data;
		} catch (err) {
			if (err?.aborted || activeRefreshController !== controller) return null;
			error.value = normalizeErrorState(err);
			if ([401, 403].includes(error.value.status)) {
				permissions.mcp_read = false;
				applyAccessPayload({ capabilities: {}, oauth: {}, oauth_connections: [], diagnostics: [], permissions: { read: false, manage: false, diagnostics: false } });
				diagnosticResults.value = [];
				createAttempt = null;
			}
			// Keep the displayed catalog as stale context; never act on stale authorizations.
			for (const flag of ['mcp_manage', 'create', 'update', 'revoke', 'diagnostics']) permissions[flag] = false;
			selectedDiagnosticTokenId.value = null;
			clearCreatedTokenSecret();
			revokeTarget.value = null;
			createDialogOpen.value = false;
			notify(error.value.message, 'error');
			return null;
		} finally {
			if (activeRefreshController === controller) { loading.value = false; activeRefreshController = null; }
		}
	}

	function clearCreatedTokenSecret() {
		createdTokenSecret.value = null;
		createdTokenItem.value = null;
	}

	function openCreateDialog() {
		if (disposed || loading.value || !permissions.mcp_manage || !permissions.create || !urls.token_create) return;
		clearCreatedTokenSecret();
		createDialogOpen.value = true;
	}

	function closeCreateDialog() {
		createDialogOpen.value = false;
		clearCreatedTokenSecret();
	}

	async function createToken(rawName) {
		if (disposed || loading.value || !permissions.mcp_manage || !permissions.create || !urls.token_create) {
			throw createTransportError({ status: 403, kind: 'forbidden', message: t('McpSurface_ReadOnlyTokensNotice') });
		}
		const lockKey = 'create-token';
		if (pendingKeys.has(lockKey)) return null;

		const trimmedName = String(rawName ?? '').trim();
		pendingKeys.add(lockKey);
		error.value = null;

		try {
			if (!createAttempt || createAttempt.name !== trimmedName) {
				createAttempt = { name: trimmedName, key: globalThis.crypto.randomUUID() };
			}
			const data = await api.createToken(urls.token_create, trimmedName, createAttempt.key);
			if (disposed || !permissions.mcp_manage || !permissions.create) return null;
			const item = data?.item;
			const tokenSecret = typeof data?.token === 'string' ? data.token : '';
			if (data?.replayed === true && item?.id && !tokenSecret) {
				tokens.value = [item, ...tokens.value.filter((v) => String(v.id) !== String(item.id))];
				createAttempt = null;
				createDialogOpen.value = false;
				notify(t('Mcp_TokenIssueUncertain'), 'warning');
				return data;
			}
			if (!item || typeof item !== 'object' || item.id === undefined || item.id === null || !tokenSecret) {
				throw createTransportError({
					status: 0,
					kind: 'invalid_response',
					code: 'invalid_response',
					message: t('Mcp_Diagnostics_InvalidResponse', 'Invalid server response'),
				});
			}

			createAttempt = null;
			tokens.value = [item, ...tokens.value.filter((v) => String(v.id) !== String(item.id))];
			if (item.status === 'active') {
				selectedDiagnosticTokenId.value = String(item.id);
			}
			// Keep one-time secret ONLY in ephemeral dialog ref; cleared immediately on dialog close/unmount.
			createdTokenSecret.value = tokenSecret;
			createdTokenItem.value = item;
			notify(data?.message || t('Mcp_Token_Created'), 'success');

			if (typeof window !== 'undefined') {
				window.dispatchEvent(new CustomEvent('shd:mcp-token-created', { detail: { id: item.id, name: item.name, prefix: item.prefix } }));
			}
			return data;
		} catch (err) {
			if (disposed) return null;
			if (err?.kind === 'timeout' || err?.kind === 'network_error' || Number(err?.status || 0) >= 500 || err?.kind === 'invalid_response') {
				err.message = t('Mcp_TokenIssueUncertain');
				await refreshTokens();
			}
			const normalized = normalizeErrorState(err);
			error.value = normalized;
			notify(normalized.message, 'error');
			throw err;
		} finally {
			pendingKeys.delete(lockKey);
		}
	}

	async function renameToken(tokenId, rawName) {
		if (disposed || loading.value || !permissions.mcp_manage || !permissions.update || !urls.token_rename_template) {
			throw createTransportError({ status: 403, kind: 'forbidden', message: t('McpSurface_ReadOnlyTokensNotice') });
		}
		const name = String(rawName ?? '').trim();
		if (!name) {
			throw createTransportError({ status: 422, kind: 'validation_error', message: t('Required') });
		}

		const lockKey = `rename-token:${tokenId}`;
		if (pendingKeys.has(lockKey)) return null;

		pendingKeys.add(lockKey);
		error.value = null;

		try {
			const data = await api.renameToken(urls.token_rename_template, tokenId, name);
			if (disposed || !permissions.update) return null;
			if (!data?.item || String(data.item.id) !== String(tokenId)) throw createTransportError({ kind: 'invalid_response', message: t('Mcp_Diagnostics_InvalidResponse') });
			tokens.value = tokens.value.map((item) => String(item.id) === String(tokenId) ? data.item : item);
			notify(data?.message || t('Mcp_Token_Updated'), 'success');
			if (typeof window !== 'undefined' && data?.item) {
				window.dispatchEvent(new CustomEvent('shd:mcp-token-renamed', { detail: { id: data.item.id, name: data.item.name } }));
			}
			return data;
		} catch (err) {
			const normalized = normalizeErrorState(err);
			error.value = normalized;
			notify(normalized.message, 'error');
			throw err;
		} finally {
			pendingKeys.delete(lockKey);
		}
	}

	function openRevokeDialog(target) {
		if (disposed || loading.value || !permissions.mcp_manage || !permissions.revoke || !target) return;
		const revokeUrl = target.kind === 'oauth' ? urls.oauth_revoke_template : urls.token_revoke_template;
		if (!revokeUrl) return;
		revokeTarget.value = { ...target };
	}

	function closeRevokeDialog() {
		revokeTarget.value = null;
	}

	async function confirmRevoke(explicitTarget = null) {
		const target = explicitTarget || revokeTarget.value;
		if (!target) return null;
		const revokeUrl = target.kind === 'oauth' ? urls.oauth_revoke_template : urls.token_revoke_template;
		if (disposed || loading.value || !permissions.mcp_manage || !permissions.revoke || !revokeUrl) {
			throw createTransportError({ status: 403, kind: 'forbidden', message: t('McpSurface_ReadOnlyTokensNotice') });
		}

		const lockKey = target.kind === 'oauth' ? `revoke-oauth:${target.id}` : `revoke-token:${target.id}`;
		if (pendingKeys.has(lockKey)) return null;

		pendingKeys.add(lockKey);
		error.value = null;

		try {
			if (target.kind === 'oauth') {
				const data = await api.revokeOauthConnection(urls.oauth_revoke_template, target.id);
				if (disposed) return null;
				if (data?.key !== target.id || !Number.isSafeInteger(data.revoked_tokens) || data.revoked_tokens < 0 ||
					!Number.isSafeInteger(data.consumed_codes) || data.consumed_codes < 0 || data.revoked_tokens + data.consumed_codes === 0) {
					throw createTransportError({
						status: 0,
						kind: 'invalid_response',
						code: 'invalid_response',
						message: t('Mcp_Diagnostics_InvalidResponse', 'Invalid server response'),
					});
				}
				oauthConnections.value = oauthConnections.value.map((item) =>
					item.key === target.id ? { ...item, status: 'revoked' } : item
				);
				notify(data?.message || t('Profile_McpOauth_Revoked'), 'success');
				if (typeof window !== 'undefined') {
					window.dispatchEvent(new CustomEvent('shd:mcp-oauth-revoked', { detail: { key: target.id } }));
				}
				revokeTarget.value = null;
				return data;
			}

			const data = await api.revokeToken(urls.token_revoke_template, target.id);
			if (disposed) return null;
			const item = data?.item;
			if (
				!item
				|| typeof item !== 'object'
				|| item.id === undefined
				|| item.id === null
				|| String(item.id) !== String(target.id)
				|| item.status !== 'revoked'
			) {
				throw createTransportError({
					status: 0,
					kind: 'invalid_response',
					code: 'invalid_response',
					message: t('Mcp_Diagnostics_InvalidResponse', 'Invalid server response'),
				});
			}
			if (String(selectedDiagnosticTokenId.value) === String(item.id)) {
				selectedDiagnosticTokenId.value = null;
			}
			tokens.value = tokens.value.map((existing) => (String(existing.id) === String(item.id) ? item : existing));
			notify(data?.message || t('Mcp_Token_Revoked'), 'success');
			if (typeof window !== 'undefined') {
				window.dispatchEvent(new CustomEvent('shd:mcp-token-revoked', { detail: { id: item.id } }));
			}
			revokeTarget.value = null;
			return data;
		} catch (err) {
			if (target.kind === 'oauth' && err?.status === 409) await loadOauthPage(oauthPage.value);
			const normalized = normalizeErrorState(err);
			error.value = normalized;
			notify(normalized.message, 'error');
			throw err;
		} finally {
			pendingKeys.delete(lockKey);
		}
	}

	async function runDiagnostic(action) {
		const normalizedAction = String(action || '');
		if (disposed || loading.value || !permissions.diagnostics) {
			throw createTransportError({ status: 403, kind: 'forbidden', message: t('Common_AccessDenied', 'Forbidden') });
		}
		if (!urls.diagnostics || allowlistedDiagnostics.value.length === 0) {
			throw createTransportError({ status: 503, kind: 'disabled', message: t('Common_Disabled', 'Disabled') });
		}
		if (!allowlistedDiagnostics.value.includes(normalizedAction)) {
			throw createTransportError({
				status: 422,
				kind: 'validation_error',
				message: t('Mcp_Diagnostics_InvalidResponse'),
			});
		}
		const token = selectedDiagnosticToken.value;
		if (!token) {
			const msg = t('Mcp_Diagnostics_TokenRequired');
			notify(msg, 'warning');
			throw createTransportError({ status: 422, kind: 'validation_error', message: msg });
		}

		const lockKey = `diagnostic:${normalizedAction}`;
		if (pendingKeys.has(lockKey)) return null;

		pendingKeys.add(lockKey);
		error.value = null;

		try {
			const data = await api.runDiagnostic(urls.diagnostics, {
				action: normalizedAction,
				tokenId: String(token.id),
			});
			if (disposed || !permissions.diagnostics) return null;
			if (data?.diagnostic_scope !== 'internal_catalog' || data.checks_external_ingress !== false || data.checks_tool_invocation !== false || data.status !== 'internal_catalog_ok') throw createTransportError({ kind: 'invalid_response', message: t('Mcp_Diagnostics_InvalidResponse') });
			const entry = {
				id: `${normalizedAction}-${Date.now()}`,
				action: normalizedAction,
				tokenId: String(token.id),
				tokenName: String(token.name || ''),
				status: data.status,
				duration_ms: Number(data?.duration_ms ?? 0),
				summary: data?.summary || {},
				error: data?.error || null,
			};
			diagnosticResults.value = [entry, ...diagnosticResults.value.slice(0, 9)];
			notify(t('Mcp_Diagnostics_ScopeBoundary'), 'info');
			return entry;
		} catch (err) {
			const normalized = normalizeErrorState(err);
			error.value = normalized;
			notify(normalized.message, 'error');
			throw err;
		} finally {
			pendingKeys.delete(lockKey);
		}
	}

	async function downloadLogo() {
		const lockKey = 'download-logo';
		if (pendingKeys.has(lockKey)) return false;

		pendingKeys.add(lockKey);
		try {
			const blob = await api.downloadLogo(organization.logo_download_url || urls.logo_download);
			if (typeof URL !== 'undefined' && typeof document !== 'undefined') {
				const objectUrl = URL.createObjectURL(blob);
				const link = document.createElement('a');
				link.href = objectUrl;
				link.download = 'shd-organization-logo.png';
				document.body.append(link);
				link.click();
				link.remove();
				window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
			}
			notify(t('Mcp_Logo_Downloaded'), 'success');
			return true;
		} catch (err) {
			notify(err?.message || t('Mcp_Logo_Download_Failed'), 'error');
			return false;
		} finally {
			pendingKeys.delete(lockKey);
		}
	}

	function dispose() {
		disposed = true;
		createAttempt = null;
		oauthController?.abort();
		oauthController = null;
		clearCreatedTokenSecret();
		createDialogOpen.value = false;
		revokeTarget.value = null;
		if (activeRefreshController) {
			activeRefreshController.abort();
			activeRefreshController = null;
		}
		activeTokensRefreshController?.abort();
		activeTokensRefreshController = null;
	}

	return {
		t,
		notify,
		mode,
		activeTab,
		activeCapKind,
		endpointSearch,
		capSearch,
		permissions,
		urls,
		apiDocs,
		organization,
		endpoint,
		selectedEndpointKey,
		moduleEndpoints,
		server,
		transport,
		authMethods,
		oauthMeta,
		tokens,
		oauthConnections, oauthPage, oauthHasMore, oauthBusy, oauthError, loadOauthPage,
		capabilities,
		allowlistedDiagnostics,
		selectedDiagnosticTokenId,
		diagnosticResults,
		loading,
		tokensLoading,
		hasLoaded,
		error,
		tokensError,
		pendingKeys,
		createDialogOpen,
		createdTokenSecret,
		createdTokenItem,
		revokeTarget,
		endpointEntries,
		selectedEndpointEntry,
		filteredEndpoints,
		clientConfigs,
		filteredToolGroups,
		filteredResources,
		filteredPrompts,
		activeTokens,
		selectedDiagnosticToken,
		moduleLabel,
		isPending,
		setActiveTab,
		setActiveCapKind,
		selectEndpoint,
		selectDiagnosticToken,
		toggleDiagnosticToken,
		formatDateTime,
		copyText,
		refreshAccess,
		refreshTokens,
		clearCreatedTokenSecret,
		openCreateDialog,
		closeCreateDialog,
		createToken,
		renameToken,
		openRevokeDialog,
		closeRevokeDialog,
		confirmRevoke,
		runDiagnostic,
		downloadLogo,
		dispose,
	};
}
