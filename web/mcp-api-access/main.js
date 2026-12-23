// © 2026 Mark Kats. Все права защищены. Копирование и переработка запрещены.

import { createApp, h } from 'vue';
import McpApiAccessRoot from './components/McpApiAccessRoot.vue';
import { createMcpApiAccessStore } from './store/useMcpApiAccessStore.js';

function readBootstrap(rootEl) {
	const id = rootEl.getAttribute('data-mcp-api-access-bootstrap-id') || 'mcp-api-access-vue-bootstrap';
	const scriptEl = document.getElementById(id);
	if (!scriptEl || !scriptEl.textContent) return null;
	try {
		return JSON.parse(scriptEl.textContent);
	} catch {
		return null;
	}
}

function mountMcpApiAccess() {
	const rootEl = document.querySelector('[data-mcp-api-access-app]');
	if (!rootEl || rootEl.dataset.mcpApiAccessMounted === '1') return;

	const bootstrap = readBootstrap(rootEl);
	if (!bootstrap) return;

	rootEl.dataset.mcpApiAccessMounted = '1';
	const store = createMcpApiAccessStore(bootstrap);
	const app = createApp({
		render: () => h(McpApiAccessRoot, { store }),
	});
	app.mount(rootEl);
	rootEl.setAttribute('data-mcp-api-access-ready', '1');
	window.SHDSvgIcons?.replaceDataIcons?.(rootEl);

	// Rebuild permissions and clear Swagger/dialog state at the real shell boundary.
	let mounted = true;
	const leave = () => {
		if (!mounted) return;
		mounted = false;
		app.unmount();
	};
	window.addEventListener('shd:organization:changed', () => { leave(); window.location.reload(); }, { once: true });
	window.addEventListener('pagehide', leave, { once: true });
	window.addEventListener('pageshow', (event) => { if (event.persisted) window.location.reload(); });
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', mountMcpApiAccess, { once: true });
} else {
	mountMcpApiAccess();
}
