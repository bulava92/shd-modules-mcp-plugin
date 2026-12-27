<template>
	<ShdModuleLayout
		v-if="store.mode.value === 'api-docs'"
		ref="layoutRef"
		:fullscreen="false"
		:scrollable="false"
		module-name="api-docs"
		manual-path="api/api-v1.md"
		page-class="mcp-api-surface__layout"
		:data-mcp-api-mode="store.mode.value"
	>
		<template #head-title>
			<h1 class="page-title">
				SHD Platform API v1
				<span class="shd-badge shd-badge--success shd-badge--square">{{ store.apiDocs.version }}</span>
				<span class="shd-badge shd-badge--neutral shd-badge--square">{{ store.apiDocs.oasLabel }}</span>
			</h1>
		</template>

		<template #head-actions>
			<a
				v-if="store.permissions.api_read && store.apiDocs.schemaUrl"
				:href="store.apiDocs.schemaUrl"
				target="_blank"
				rel="noopener"
				class="pb-btn"
			>
				{{ store.t('ApiDocs_OpenApiJson') }}
			</a>
			<a
				v-if="store.permissions.mcp_read && store.urls.mcp_access"
				:href="store.urls.mcp_access"
				class="pb-btn"
			>
				{{ store.t('ApiDocsSurface_OpenMcpAccess') }}
			</a>
		</template>

		<template v-if="apiPanel?.hasSchemaUrl" #filters>
			<PromptFilters
				v-model="apiPanel.filterModel"
				:fields="apiPanel.filterFields"
				:actions="apiPanel.filterActions"
				:aria-label="store.t('Common_Search')"
				@reset="apiPanel.onResetFilter"
				@action="apiPanel.onFilterAction"
			/>
		</template>

		<div ref="rootEl" class="mcp-api-surface__root" :data-mcp-api-mode="store.mode.value">
			<div
				v-if="!store.permissions.api_read"
				class="shd-notice shd-notice--error mcp-api-surface__alert mcp-api-surface__alert--danger"
				role="alert"
				data-mcp-state="forbidden"
			>
				<div class="mcp-api-surface__alert-copy">
					<strong>{{ store.t('Common_AccessDenied') }}</strong>
				</div>
			</div>
			<ApiDocumentationPanel v-else ref="apiPanel" :store="store" />
		</div>
	</ShdModuleLayout>

	<ShdModuleLayout
		v-else
		ref="layoutRef"
		:fullscreen="false"
		:scrollable="false"
		module-name="mcp-api-access"
		manual-path="mcp-system-data/mcp-system-data.md"
		page-class="mcp-api-surface__layout"
		:title="store.t('Mcp_Access_Title')"
		:subtitle="store.t('McpSurface_PageSubtitle')"
		:refreshable="true"
		:refreshing="store.loading.value"
		:data-mcp-api-mode="store.mode.value"
		@refresh="store.refreshAccess()"
	>
		<template #head-title-badge>
			<span v-if="store.server.protocol" class="shd-badge shd-badge--success shd-badge--square">
				{{ store.server.protocol }}
			</span>
		</template>

		<template #head-actions>
			<a
				v-if="store.permissions.api_read && store.urls.api_docs"
				:href="store.urls.api_docs"
				class="pb-btn"
			>
				{{ store.t('McpSurface_OpenApiDocs') }}
			</a>
		</template>

		<template v-if="store.permissions.mcp_read && store.hasLoaded.value && searchField" #filters>
			<PromptFilters
				:fields="[searchField]"
				:model-value="{ search: searchValue }"
				:actions="[{ action: 'reset' }]"
				:show-reset="Boolean(searchValue)"
				:aria-label="searchField.label"
				@update:model-value="searchValue = $event.search"
				@reset="searchValue = ''"
			/>
		</template>

		<div ref="rootEl" class="mcp-api-surface__root" :data-mcp-api-mode="store.mode.value">
			<div
				v-if="!store.permissions.mcp_read"
				class="shd-notice shd-notice--error mcp-api-surface__alert mcp-api-surface__alert--danger"
				role="alert"
				data-mcp-state="forbidden"
			>
				<div class="mcp-api-surface__alert-copy">
					<strong>{{ store.t('Common_AccessDenied') }}</strong>
				</div>
			</div>

			<template v-else>
				<TransportNavigation :store="store" />

				<div
					v-if="store.error.value"
					class="shd-notice shd-notice--between mcp-api-surface__alert"
					:class="alertToneClass"
					role="alert"
					:data-error-kind="store.error.value.kind"
				>
					<div class="mcp-api-surface__alert-copy">
						<strong>{{ store.error.value.message }}</strong>
						<span v-if="store.error.value.status" class="mcp-api-surface__alert-code">
							HTTP {{ store.error.value.status }}
						</span>
					</div>
					<button
						v-if="store.error.value.kind !== 'forbidden'"
						type="button"
						class="pb-btn"
						:disabled="store.loading.value"
						@click="store.refreshAccess()"
					>
						{{ store.t('Common_Retry') }}
					</button>
				</div>

				<div
					v-if="store.loading.value && !store.hasLoaded.value"
					class="mcp-api-surface__schema-state"
					role="status"
					data-mcp-state="loading"
				>
					{{ store.t('Common_Loading') }}
				</div>

				<template v-else-if="store.hasLoaded.value">
					<section
						v-if="store.activeTab.value === 'connection'"
						id="mcp-panel-connection"
						class="mcp-api-surface__panel"
						role="tabpanel"
						aria-labelledby="mcp-tab-connection"
					>
						<AccessSummary :store="store" />
					</section>

					<section
						v-else-if="store.activeTab.value === 'tokens'"
						id="mcp-panel-tokens"
						class="mcp-api-surface__panel"
						role="tabpanel"
						aria-labelledby="mcp-tab-tokens"
					>
						<TokenList :store="store" />
						<TransportDiagnostics :store="store" />
					</section>

					<section
						v-else-if="store.activeTab.value === 'capabilities'"
						id="mcp-panel-capabilities"
						class="mcp-api-surface__panel"
						role="tabpanel"
						aria-labelledby="mcp-tab-capabilities"
					>
						<ProfileCard class="profile-card-theme">
							<template #head>
								<div class="mcp-api-surface__cap-toolbar">
									<div
										class="mcp-api-surface__cap-filters"
										role="group"
										:aria-label="store.t('Mcp_Capabilities')"
									>
										<button
											type="button"
											class="pb-btn"
											:class="{ 'is-active': store.activeCapKind.value === 'tools' }"
											:aria-pressed="store.activeCapKind.value === 'tools' ? 'true' : 'false'"
											data-mcp-cap-kind="tools"
											@click="store.setActiveCapKind('tools')"
										>
											<span>{{ store.t('Mcp_Tools') }}</span>
											<span class="shd-badge shd-badge--neutral shd-badge--sm">{{ store.capabilities.tools_count }}</span>
										</button>
										<button
											type="button"
											class="pb-btn"
											:class="{ 'is-active': store.activeCapKind.value === 'resources' }"
											:aria-pressed="store.activeCapKind.value === 'resources' ? 'true' : 'false'"
											data-mcp-cap-kind="resources"
											@click="store.setActiveCapKind('resources')"
										>
											<span>{{ store.t('Mcp_Resources') }}</span>
											<span class="shd-badge shd-badge--neutral shd-badge--sm">{{ store.capabilities.resources_count }}</span>
										</button>
										<button
											type="button"
											class="pb-btn"
											:class="{ 'is-active': store.activeCapKind.value === 'prompts' }"
											:aria-pressed="store.activeCapKind.value === 'prompts' ? 'true' : 'false'"
											data-mcp-cap-kind="prompts"
											@click="store.setActiveCapKind('prompts')"
										>
											<span>{{ store.t('Mcp_Prompts') }}</span>
											<span class="shd-badge shd-badge--neutral shd-badge--sm">{{ store.capabilities.prompts_count }}</span>
										</button>
									</div>
								</div>
							</template>

							<ToolCatalog v-if="store.activeCapKind.value === 'tools'" :store="store" />
							<ResourcePromptCatalog v-else :store="store" />
						</ProfileCard>
					</section>
				</template>

				<TokenCreateDialog v-if="store.permissions.mcp_manage && store.permissions.create && store.urls.token_create" :store="store" />
				<TokenRevokeDialog v-if="store.permissions.mcp_manage && store.permissions.revoke" :store="store" />
			</template>
		</div>
	</ShdModuleLayout>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import PromptFilters from '@shd/host-shared/components/PromptFilters.vue';
import ProfileCard from '@shd/host-shared/components/ProfileCard.vue';
import ShdModuleLayout from '@shd/host-shared/components/ShdModuleLayout.vue';
import AccessSummary from './AccessSummary.vue';
import ApiDocumentationPanel from './ApiDocumentationPanel.vue';
import ResourcePromptCatalog from './ResourcePromptCatalog.vue';
import TokenCreateDialog from './TokenCreateDialog.vue';
import TokenList from './TokenList.vue';
import TokenRevokeDialog from './TokenRevokeDialog.vue';
import ToolCatalog from './ToolCatalog.vue';
import TransportDiagnostics from './TransportDiagnostics.vue';
import TransportNavigation from './TransportNavigation.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const layoutRef = ref(null);
const rootEl = ref(null);
const apiPanel = ref(null);
const searchField = computed(() => {
	const tab = props.store.activeTab.value;
	if (tab !== 'connection' && tab !== 'capabilities') return null;
	const label = props.store.t(tab === 'connection' ? 'Mcp_Modules_Search' : 'Mcp_Capabilities_Search');
	return { id: 'search', type: 'search', model: 'search', label, placeholder: label };
});
const searchValue = computed({
	get: () => props.store.activeTab.value === 'connection' ? props.store.endpointSearch.value : props.store.capSearch.value,
	set(value) {
		if (props.store.activeTab.value === 'connection') props.store.endpointSearch.value = value;
		else props.store.capSearch.value = value;
	},
});

const alertToneClass = computed(() => {
	const kind = props.store.error.value?.kind || '';
	if (kind === 'rate_limited' || kind === 'timeout' || kind === 'offline' || kind === 'conflict') {
		return 'shd-notice--warning mcp-api-surface__alert--warn';
	}
	return 'shd-notice--error mcp-api-surface__alert--danger';
});

function refreshSvgIcons() {
	nextTick(() => {
		const target = layoutRef.value?.$el || rootEl.value;
		if (target && window.SHDSvgIcons?.replaceDataIcons) {
			window.SHDSvgIcons.replaceDataIcons(target);
			window.SHDSvgIcons.normalizeTree?.(target);
		}
	});
}

watch(
	() => [props.store.activeTab.value, props.store.activeCapKind.value],
	() => refreshSvgIcons()
);

onMounted(() => {
	if (
		props.store.mode.value === 'mcp-access'
		&& props.store.permissions.mcp_read
		&& !props.store.hasLoaded.value
		&& !props.store.error.value
	) {
		void props.store.refreshAccess();
	}
	refreshSvgIcons();
});

onBeforeUnmount(() => {
	props.store.dispose();
});
</script>
