<template>
	<div class="mcp-api-surface__api-docs">
		<div
			v-if="!store.permissions.api_read"
			class="shd-notice shd-notice--error mcp-api-surface__alert mcp-api-surface__alert--danger"
			role="alert"
			data-schema-state="forbidden"
		>
			<div class="mcp-api-surface__alert-copy">
				<strong>{{ store.t('Common_AccessDenied') }}</strong>
			</div>
		</div>

		<template v-else>
			<PromptFilters
				v-if="hasSchemaUrl"
				v-model="filterModel"
				:fields="filterFields"
				:actions="filterActions"
				:aria-label="store.t('Common_Search')"
				@reset="onResetFilter"
				@action="onFilterAction"
			/>

			<ProfileCard v-if="store.apiDocs.introHtml" class="api-docs-intro-card profile-card-theme">
				<template #head>
					<p class="api-docs-intro-lede">{{ store.t('ApiDocs_IntroLede') }}</p>
				</template>
				<div ref="introEl" class="api-docs-intro" v-html="store.apiDocs.introHtml" />
			</ProfileCard>

			<div class="api-docs-swagger-wrap profile-card-theme">
				<div
					v-if="schemaStatus === 'disabled'"
					class="shd-notice shd-notice--neutral mcp-api-surface__notice"
					role="status"
					data-schema-state="disabled"
				>
					{{ store.t('Common_Disabled') }}
				</div>
				<div
					v-else-if="schemaStatus === 'loading'"
					class="mcp-api-surface__schema-state"
					role="status"
					data-schema-state="loading"
				>
					{{ store.t('ApiDocsSurface_SchemaLoading') }}
				</div>
				<div
					v-else-if="schemaStatus === 'error'"
					class="shd-notice shd-notice--error shd-notice--between mcp-api-surface__alert mcp-api-surface__alert--danger"
					role="alert"
					data-schema-state="error"
				>
					<div class="mcp-api-surface__alert-copy">
						<strong>{{ store.t('ApiDocsSurface_SchemaError') }}</strong>
					</div>
					<button type="button" class="pb-btn" @click="mountSwagger()">
						{{ store.t('Common_Retry') }}
					</button>
				</div>
				<div v-show="schemaStatus === 'ready'" id="swagger-ui" ref="swaggerRootEl"></div>
			</div>
		</template>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ProfileCard from '@shd/host-shared/components/ProfileCard.vue';
import PromptFilters from '@shd/host-shared/components/PromptFilters.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const introEl = ref(null);
const swaggerRootEl = ref(null);
const filterModel = ref({ filter: '' });
const hasSchemaUrl = computed(() => Boolean(String(props.store.apiDocs.schemaUrl || '').trim()));
const schemaStatus = ref(
	!props.store.permissions.api_read ? 'forbidden' : (hasSchemaUrl.value ? 'loading' : 'disabled')
);

let filterTimer = null;
let copyObserver = null;
let swaggerInstance = null;

const filterFields = computed(() => [
	{
		id: 'api-docs-filter',
		model: 'filter',
		type: 'search',
		label: props.store.t('Common_Search'),
		placeholder: props.store.t('ApiDocs_FilterPlaceholder'),
		inputAttributes: {
			id: 'api-docs-filter',
			'aria-label': props.store.t('Common_Search'),
			autocomplete: 'off',
		},
	},
]);

const filterActions = computed(() => [
	{
		id: 'reset',
		action: 'reset',
		label: props.store.t('Common_Reset'),
		attributes: {
			'data-api-docs-reset': 'true',
			title: props.store.t('Common_Reset'),
			'aria-label': props.store.t('Common_Reset'),
		},
	},
	{
		id: 'authorize',
		action: 'authorize',
		label: props.store.t('Authorization'),
		class: 'primary',
		attributes: {
			'data-api-docs-authorize': 'true',
			'aria-label': props.store.t('Authorization'),
		},
	},
]);

function decorateIntroStatusCodes() {
	const container = introEl.value;
	if (!container) return;
	container.querySelectorAll('li code').forEach((code) => {
		const li = code.closest('li');
		if (!li || li.querySelector('code') !== code) return;
		const text = String(code.textContent || '').trim();
		if (!/^[1-5][0-9]{2}$/.test(text)) return;
		const tone = text[0] === '2'
			? 'intro-status--ok'
			: (text[0] === '4' || text[0] === '5' ? 'intro-status--err' : 'intro-status--warn');
		code.classList.add('intro-status', tone);
	});
}

function applyCopyButtonIcons() {
	const root = swaggerRootEl.value;
	if (!root) return;
	root.querySelectorAll('.copy-to-clipboard button:not([data-api-docs-copy-icon])').forEach((button) => {
		button.innerHTML = typeof window !== 'undefined' && window.SHDSvgIcons?.html
			? window.SHDSvgIcons.html('copy')
			: '<span data-svg-icon="copy" aria-hidden="true"></span>';
		button.setAttribute('data-api-docs-copy-icon', 'true');
	});
}

function mountSwagger() {
	if (!props.store.permissions.api_read) {
		schemaStatus.value = 'forbidden';
		return;
	}
	if (!hasSchemaUrl.value) {
		schemaStatus.value = 'disabled';
		return;
	}
	const root = swaggerRootEl.value;
	if (!root) return;

	if (copyObserver) {
		copyObserver.disconnect();
		copyObserver = null;
	}

	if (typeof window === 'undefined' || typeof window.SwaggerUIBundle !== 'function') {
		schemaStatus.value = 'error';
		return;
	}

	schemaStatus.value = 'loading';
	copyObserver = new MutationObserver(applyCopyButtonIcons);
	copyObserver.observe(root, { childList: true, subtree: true });
	applyCopyButtonIcons();

	const presets = [window.SwaggerUIBundle.presets.apis];
	if (window.SwaggerUIStandalonePreset) {
		presets.push(window.SwaggerUIStandalonePreset);
	}

	try {
		swaggerInstance = window.SwaggerUIBundle({
			url: props.store.apiDocs.schemaUrl,
			dom_id: '#swagger-ui',
			deepLinking: true,
			presets,
			plugins: [
				window.SwaggerUIBundle.plugins.DownloadUrl,
				function operationTagCardPlugin() {
					return {
						wrapComponents: {
							OperationTag(Original, system) {
								const R = system.React;
								return function OperationTagWrapper(tagProps) {
									return R.createElement(
										'div',
										{ className: 'profile-card profile-card--body-only api-docs-tag-card' },
										R.createElement('div', { className: 'profile-card__body' }, R.createElement(Original, tagProps))
									);
								};
							},
						},
					};
				},
				function hideInfoAndFilterPlugin() {
					return {
						components: {
							info() {
								return null;
							},
							FilterContainer() {
								return null;
							},
						},
					};
				},
			],
			layout: 'BaseLayout',
			docExpansion: 'list',
			defaultModelsExpandDepth: -1,
			defaultModelExpandDepth: 1,
			filter: false,
			showExtensions: true,
			showCommonExtensions: true,
			tryItOutEnabled: true,
			persistAuthorization: true,
			onComplete() {
				schemaStatus.value = 'ready';
				applyCopyButtonIcons();
			},
			onFailure() {
				schemaStatus.value = 'error';
			},
		});
		window.ui = swaggerInstance;
	} catch {
		schemaStatus.value = 'error';
	}
}

watch(
	() => filterModel.value.filter,
	(nextValue) => {
		if (filterTimer) {
			window.clearTimeout(filterTimer);
		}
		filterTimer = window.setTimeout(() => {
			swaggerInstance?.getSystem?.()?.layoutActions?.updateFilter?.(String(nextValue || ''));
		}, 250);
	}
);

function onResetFilter() {
	if (filterTimer) {
		window.clearTimeout(filterTimer);
		filterTimer = null;
	}
	filterModel.value = { filter: '' };
	swaggerInstance?.getSystem?.()?.layoutActions?.updateFilter?.('');
	const input = document.getElementById('api-docs-filter');
	input?.focus?.({ preventScroll: true });
}

function onFilterAction(action) {
	if (action?.action !== 'authorize') return;
	const system = swaggerInstance?.getSystem?.();
	if (!system?.authActions?.showDefinitions || !system?.authSelectors?.definitionsToAuthorize) return;
	system.authActions.showDefinitions(system.authSelectors.definitionsToAuthorize());
}

onMounted(() => {
	decorateIntroStatusCodes();
	mountSwagger();
});

onBeforeUnmount(() => {
	if (filterTimer) {
		window.clearTimeout(filterTimer);
		filterTimer = null;
	}
	if (copyObserver) {
		copyObserver.disconnect();
		copyObserver = null;
	}
	swaggerInstance = null;
});
</script>
