// © 2026 Mark Kats. Все права защищены. Копирование и переработка запрещены.

const DEFAULT_TIMEOUT_MS = 20000;

function defaultTranslate(key, fallback = '') {
	if (typeof window !== 'undefined' && typeof window.t === 'function') {
		const translated = window.t(key);
		if (translated && translated !== key) {
			return translated;
		}
	}
	return fallback || key;
}

function readCsrfToken() {
	if (typeof document === 'undefined') return '';
	const meta = document.querySelector('meta[name="csrf-token"]');
	return meta ? String(meta.getAttribute('content') || '') : '';
}

export function classifyTransportStatus(status) {
	const code = Number(status) || 0;
	if (code === 401) return 'unauthorized';
	if (code === 403) return 'forbidden';
	if (code === 404) return 'not_found';
	if (code === 409) return 'conflict';
	if (code === 422) return 'validation_error';
	if (code === 429) return 'rate_limited';
	if (code === 503) return 'service_unavailable';
	if (code >= 500) return 'server_error';
	if (code >= 400) return 'client_error';
	return 'network_error';
}

export function extractTransportErrorMessage(payload, status, t = defaultTranslate) {
	if (payload && typeof payload === 'object') {
		if (payload.errors && typeof payload.errors === 'object') {
			for (const entry of Object.values(payload.errors)) {
				if (Array.isArray(entry) && entry.length > 0 && entry[0]) {
					return String(entry[0]);
				}
				if (typeof entry === 'string' && entry.trim()) {
					return entry.trim();
				}
			}
		}
		if (payload.error && typeof payload.error === 'object') {
			if (typeof payload.error.message === 'string' && payload.error.message.trim()) {
				return payload.error.message.trim();
			}
		}
		if (typeof payload.error === 'string' && payload.error.trim()) {
			return payload.error.trim();
		}
		if (typeof payload.message === 'string' && payload.message.trim()) {
			return payload.message.trim();
		}
	}

	const kind = classifyTransportStatus(status);
	if (kind === 'rate_limited') return t('McpSurface_RateLimitError', 'Rate limit exceeded (429). Please retry shortly.');
	if (kind === 'conflict') return t('Api_Conflict', 'The resource changed in another request. Refresh it and try again.');
	if (kind === 'service_unavailable') return t('Mcp_Catalog_Unavailable', 'MCP catalog is unavailable');
	if (kind === 'forbidden') return t('Common_Error', 'Forbidden');
	if (kind === 'unauthorized') return t('Common_Error', 'Unauthorized');
	if (kind === 'not_found') return t('Common_Error', 'Not found');
	if (kind === 'validation_error') return t('Required', 'Validation error');
	return t('Common_Error', 'Request failed');
}

export function createTransportError({ status = 0, kind = '', code = '', message = '', details = null, aborted = false, timeout = false, offline = false }) {
	const resolvedKind = kind || (timeout ? 'timeout' : (offline ? 'offline' : classifyTransportStatus(status)));
	const error = new Error(message || resolvedKind);
	error.status = Number(status) || 0;
	error.kind = resolvedKind;
	error.code = code || resolvedKind;
	error.details = details;
	error.aborted = Boolean(aborted);
	error.timeout = Boolean(timeout);
	error.offline = Boolean(offline);
	return error;
}

function readTextWithSignal(response, signal) {
	if (!signal) {
		return response.text();
	}
	if (signal.aborted) {
		const err = new Error('Aborted');
		err.name = 'AbortError';
		return Promise.reject(err);
	}
	return new Promise((resolve, reject) => {
		const onAbort = () => {
			const err = new Error('Aborted');
			err.name = 'AbortError';
			reject(err);
		};
		signal.addEventListener('abort', onAbort, { once: true });
		Promise.resolve(response.text()).then(
			(value) => {
				signal.removeEventListener('abort', onAbort);
				resolve(value);
			},
			(err) => {
				signal.removeEventListener('abort', onAbort);
				reject(err);
			}
		);
	});
}

function parseJsonPayload(text) {
	const raw = String(text ?? '').trim();
	if (!raw) {
		return { ok: false, data: null };
	}
	try {
		const parsed = JSON.parse(raw);
		if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
			return { ok: false, data: null };
		}
		return { ok: true, data: parsed };
	} catch {
		return { ok: false, data: null };
	}
}

export function createMcpApiAccessApi(options = {}) {
	const fetchImpl = options.fetchImpl || ((...args) => fetch(...args));
	const timeoutMs = Number(options.timeoutMs) > 0 ? Number(options.timeoutMs) : DEFAULT_TIMEOUT_MS;
	const t = options.t || defaultTranslate;
	const getCsrf = options.getCsrfToken || readCsrfToken;
	const isOnline = options.isOnline || (() => (typeof navigator === 'undefined' ? true : navigator.onLine !== false));

	async function requestJson(url, { method = 'GET', body = null, signal = undefined } = {}) {
		if (!url || typeof url !== 'string') {
			throw createTransportError({
				status: 403,
				kind: 'forbidden',
				code: 'forbidden',
				message: t('Common_Error', 'Forbidden'),
			});
		}

		if (!isOnline()) {
			throw createTransportError({
				status: 0,
				kind: 'offline',
				code: 'offline',
				offline: true,
				message: t('Common_Offline', 'Offline'),
			});
		}

		const upperMethod = String(method || 'GET').toUpperCase();
		const headers = {
			Accept: 'application/json',
			'X-Requested-With': 'XMLHttpRequest',
		};

		if (upperMethod !== 'GET') {
			const token = getCsrf();
			if (token) {
				headers['X-CSRF-TOKEN'] = token;
			}
		}

		let encodedBody;
		if (body !== null && body !== undefined && upperMethod !== 'GET') {
			headers['Content-Type'] = 'application/json';
			encodedBody = JSON.stringify(body);
		}

		const controller = new AbortController();
		let timedOut = false;
		const onExternalAbort = () => controller.abort();
		if (signal) {
			if (signal.aborted) {
				throw createTransportError({ aborted: true, kind: 'aborted', message: 'Aborted' });
			}
			signal.addEventListener('abort', onExternalAbort, { once: true });
		}

		const timer = setTimeout(() => {
			timedOut = true;
			controller.abort();
		}, timeoutMs);

		let response;
		let text = '';
		try {
			response = await fetchImpl(url, {
				method: upperMethod,
				headers,
				body: encodedBody,
				credentials: 'same-origin',
				signal: controller.signal,
			});
			text = await readTextWithSignal(response, controller.signal);
		} catch (err) {
			if (timedOut) {
				throw createTransportError({
					status: 0,
					kind: 'timeout',
					code: 'timeout',
					timeout: true,
					message: t('McpSurface_TimeoutError', 'Transport request timed out.'),
				});
			}
			if (err && err.name === 'AbortError') {
				throw createTransportError({
					status: 0,
					kind: 'aborted',
					code: 'aborted',
					aborted: true,
					message: 'Aborted',
				});
			}
			const offlineNow = !isOnline();
			throw createTransportError({
				status: 0,
				kind: offlineNow ? 'offline' : 'network_error',
				code: offlineNow ? 'offline' : 'network_error',
				offline: offlineNow,
				message: offlineNow ? t('Common_Offline', 'Offline') : t('Common_Error', 'Network error'),
			});
		} finally {
			clearTimeout(timer);
			if (signal) {
				signal.removeEventListener('abort', onExternalAbort);
			}
		}

		const parsed = parseJsonPayload(text);
		if (!response.ok) {
			const data = parsed.data || {};
			const kind = classifyTransportStatus(response.status);
			const code = (data && typeof data.error === 'object' && data.error?.code)
				? String(data.error.code)
				: kind;
			throw createTransportError({
				status: response.status,
				kind,
				code,
				message: extractTransportErrorMessage(data, response.status, t),
				details: data?.errors || data?.error?.details || null,
			});
		}

		if (!parsed.ok) {
			throw createTransportError({
				status: response.status,
				kind: 'invalid_response',
				code: 'invalid_response',
				message: t('Mcp_Diagnostics_InvalidResponse', 'Invalid server response'),
			});
		}

		return parsed.data;
	}

	return {
		fetchAccess(url, opts = {}) {
			return requestJson(url, { method: 'GET', signal: opts.signal });
		},

		fetchTokens(url, opts = {}) {
			return requestJson(`${url}${String(url).includes('?') ? '&' : '?'}section=tokens`, { method: 'GET', signal: opts.signal });
		},

		fetchOauthPage(url, page, opts = {}) {
			return requestJson(`${url}${String(url).includes('?') ? '&' : '?'}section=oauth&oauth_page=${page}`, { signal: opts.signal });
		},

		createToken(url, name, key) {
			return requestJson(url, { method: 'POST', body: { name, idempotency_key: key } });
		},

		renameToken(templateUrl, tokenId, name) {
			if (!templateUrl) {
				return Promise.reject(createTransportError({ status: 403, kind: 'forbidden', message: t('Common_Error', 'Forbidden') }));
			}
			const url = String(templateUrl).replace('__TOKEN__', encodeURIComponent(String(tokenId)));
			return requestJson(url, { method: 'PATCH', body: { name } });
		},

		revokeToken(templateUrl, tokenId) {
			if (!templateUrl) {
				return Promise.reject(createTransportError({ status: 403, kind: 'forbidden', message: t('Common_Error', 'Forbidden') }));
			}
			const url = String(templateUrl).replace('__TOKEN__', encodeURIComponent(String(tokenId)));
			return requestJson(url, { method: 'DELETE' });
		},

		revokeOauthConnection(templateUrl, connectionKey) {
			if (!templateUrl) {
				return Promise.reject(createTransportError({ status: 403, kind: 'forbidden', message: t('Common_Error', 'Forbidden') }));
			}
			const url = String(templateUrl).replace('__CONNECTION__', encodeURIComponent(String(connectionKey)));
			return requestJson(url, { method: 'DELETE' });
		},

		runDiagnostic(url, { action, tokenId }) {
			return requestJson(url, {
				method: 'POST',
				body: {
					action: String(action || ''),
					token_id: String(tokenId),
				},
			});
		},

		async downloadLogo(url) {
			if (!url) {
				throw createTransportError({
					status: 422,
					kind: 'validation_error',
					message: t('Mcp_Logo_Download_Failed', 'The logo PNG could not be prepared within 10 KB'),
				});
			}
			const response = await fetchImpl(url, {
				credentials: 'same-origin',
				headers: { Accept: 'image/png' },
			});
			if (!response.ok) {
				throw createTransportError({
					status: response.status,
					kind: classifyTransportStatus(response.status),
					message: t('Mcp_Logo_Download_Failed', 'The logo PNG could not be prepared within 10 KB'),
				});
			}
			const blob = await response.blob();
			if (blob.type !== 'image/png' || blob.size > 10 * 1024) {
				throw createTransportError({
					status: 422,
					kind: 'validation_error',
					message: t('Mcp_Logo_Download_Failed', 'The logo PNG could not be prepared within 10 KB'),
				});
			}
			return blob;
		},
	};
}
