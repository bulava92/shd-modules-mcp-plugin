<template>
	<div class="mcp-api-surface__summary">
		<ProfileCard class="profile-card-theme">
			<div class="mcp-api-surface__overview">
				<button
					v-if="store.endpoint.value"
					type="button"
					class="mcp-api-surface__overview-endpoint"
					:title="store.t('Common_Copy')"
					:aria-label="`${store.t('Common_Copy')}: ${store.endpoint.value}`"
					@click="store.copyText(store.endpoint.value)"
				>
					<span class="mcp-api-surface__meta-label">{{ store.t('Mcp_Endpoint') }}</span>
					<code class="mcp-api-surface__overview-url">{{ store.endpoint.value }}</code>
					<span data-svg-icon="copy" data-svg-size="sm" aria-hidden="true"></span>
				</button>

				<div class="mcp-api-surface__overview-meta">
					<span v-for="item in overviewMeta" :key="item.key" class="mcp-api-surface__overview-meta-item">
						<span class="mcp-api-surface__meta-label">{{ item.label }}</span>
						<b>{{ item.value }}</b>
					</span>
				</div>
			</div>
		</ProfileCard>

		<div class="mcp-api-surface__connect-grid">
			<ProfileCard class="profile-card-theme">
				<template #head>
					<div class="mcp-api-surface__card-head">
						<div class="mcp-api-surface__head-copy">
							<h2 class="mcp-api-surface__card-title">{{ store.t('Mcp_Endpoints') }}</h2>
							<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Endpoints_Hint') }}</p>
						</div>
						<div class="mcp-api-surface__head-actions">
							<button
								type="button"
								class="pb-btn"
								:disabled="store.isPending('download-logo')"
								:aria-busy="store.isPending('download-logo') ? 'true' : undefined"
								:title="store.t('Mcp_Logo_Download_Hint')"
								@click="store.downloadLogo()"
							>
								<span data-svg-icon="download-cloud" data-svg-size="sm" aria-hidden="true"></span>
								<span>{{ store.t('Mcp_Logo_Download') }}</span>
							</button>
							<a
								class="pb-btn"
								:href="store.urls.plugin_repo"
								target="_blank"
								rel="noopener noreferrer"
								:title="store.t('Mcp_Plugin_Download_Hint')"
							>
								<span data-svg-icon="download-cloud" data-svg-size="sm" aria-hidden="true"></span>
								<span>{{ store.t('Mcp_Plugin_Download') }}</span>
							</a>
						</div>
					</div>
				</template>

				<div class="mcp-api-surface__search-row">
					<input
						v-model="store.endpointSearch.value"
						type="search"
						class="pb-input"
						:placeholder="store.t('Mcp_Modules_Search')"
						:aria-label="store.t('Mcp_Modules_Search')"
						autocomplete="off"
					/>
				</div>

				<div v-if="store.filteredEndpoints.value.total > 0" class="mcp-api-surface__endpoint-groups">
					<div v-if="store.filteredEndpoints.value.full.length" class="mcp-api-surface__endpoint-modules">
						<button
							v-for="item in store.filteredEndpoints.value.full"
							:key="`full-${item.key}`"
							type="button"
							class="mcp-access__endpoint-module"
							:class="{ 'is-selected': isSelected(item) }"
							:aria-pressed="isSelected(item) ? 'true' : 'false'"
							@click="store.selectEndpoint(item)"
						>
							<span class="mcp-access__endpoint-module-label">{{ item.label }}</span>
						</button>
					</div>

					<div v-if="store.filteredEndpoints.value.internal.length" class="mcp-api-surface__endpoint-group">
						<div class="mcp-api-surface__group-label">{{ store.t('Mcp_InternalModules') }}</div>
						<div class="mcp-api-surface__endpoint-modules">
							<button
								v-for="item in store.filteredEndpoints.value.internal"
								:key="item.key"
								type="button"
								class="mcp-access__endpoint-module"
								:class="{ 'is-selected': isSelected(item) }"
								:aria-pressed="isSelected(item) ? 'true' : 'false'"
								@click="store.selectEndpoint(item)"
							>
								<span class="mcp-access__endpoint-module-label">{{ item.label }}</span>
							</button>
						</div>
					</div>

					<div v-if="store.filteredEndpoints.value.external.length" class="mcp-api-surface__endpoint-group">
						<div class="mcp-api-surface__group-label">{{ store.t('Mcp_ExternalModules') }}</div>
						<div class="mcp-api-surface__endpoint-modules">
							<button
								v-for="item in store.filteredEndpoints.value.external"
								:key="item.key"
								type="button"
								class="mcp-access__endpoint-module"
								:class="{ 'is-selected': isSelected(item) }"
								:aria-pressed="isSelected(item) ? 'true' : 'false'"
								@click="store.selectEndpoint(item)"
							>
								<span class="mcp-access__endpoint-module-label">{{ item.label }}</span>
							</button>
						</div>
					</div>
				</div>

				<p v-else class="shd-empty-state shd-empty-state--widget">{{ store.t('Mcp_Search_Empty') }}</p>

				<div v-if="selectedEntry" class="mcp-api-surface__endpoint-details">
					<div class="mcp-api-surface__group-label">{{ store.t('Mcp_Endpoint_Details') }}</div>
					<div class="mcp-api-surface__detail-rows">
						<button
							type="button"
							class="mcp-api-surface__detail-row"
							:title="`${store.t('Common_Copy')}: ${store.t('Common_Name_2')}`"
							@click="store.copyText(selectedEntry.displayName)"
						>
							<span class="mcp-api-surface__detail-label">{{ store.t('Common_Name_2') }}</span>
							<code class="mcp-api-surface__detail-value">{{ selectedEntry.displayName }}</code>
						</button>
						<button
							type="button"
							class="mcp-api-surface__detail-row"
							:title="`${store.t('Common_Copy')}: ${store.t('Common_Description_2')}`"
							@click="store.copyText(selectedEntry.description)"
						>
							<span class="mcp-api-surface__detail-label">{{ store.t('Common_Description_2') }}</span>
							<code class="mcp-api-surface__detail-value">{{ selectedEntry.description }}</code>
						</button>
						<button
							type="button"
							class="mcp-api-surface__detail-row"
							:title="`${store.t('Common_Copy')}: ${store.t('Mcp_Endpoint_Field_Url')}`"
							@click="store.copyText(selectedEntry.url)"
						>
							<span class="mcp-api-surface__detail-label">{{ store.t('Mcp_Endpoint_Field_Url') }}</span>
							<code class="mcp-api-surface__detail-value">{{ selectedEntry.url }}</code>
						</button>
					</div>
				</div>
			</ProfileCard>

			<ProfileCard class="profile-card-theme">
				<template #head>
					<div class="mcp-api-surface__card-head">
						<div class="mcp-api-surface__head-copy">
							<h2 class="mcp-api-surface__card-title">{{ store.t('Mcp_Configs') }}</h2>
							<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Config_Hint') }}</p>
						</div>
						<button
							v-if="store.permissions.mcp_manage && store.permissions.create && store.urls.token_create"
							type="button"
							class="pb-btn"
							@click="store.openCreateDialog()"
						>
							{{ store.t('Mcp_Token_Create') }}
						</button>
					</div>
				</template>

				<div class="mcp-api-surface__configs">
					<article v-for="cfg in store.clientConfigs.value" :key="cfg.id" class="mcp-api-surface__config">
						<div class="mcp-api-surface__config-head">
							<strong>{{ cfg.name }}</strong>
							<button type="button" class="pb-btn" @click="store.copyText(cfg.text)">
								{{ store.t('Common_Copy') }}
							</button>
						</div>
						<pre class="mcp-api-surface__pre">{{ cfg.text }}</pre>
					</article>
				</div>
			</ProfileCard>
		</div>
	</div>
</template>

<script setup>
import { computed } from 'vue';
import ProfileCard from '@shd/host-shared/components/ProfileCard.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const selectedEntry = computed(() => props.store.selectedEndpointEntry.value);

const overviewMeta = computed(() => [
	{
		key: 'auth',
		label: props.store.t('Authorization'),
		value: props.store.authMethods.value.join(', ') || '—',
	},
	{
		key: 'server',
		label: props.store.t('Common_Shared_7BFD5F6E7F5B'),
		value: [props.store.server.name, props.store.server.version].filter(Boolean).join(' ') || '—',
	},
	{
		key: 'protocol',
		label: props.store.t('Common_Protocol'),
		value: props.store.server.protocol || '—',
	},
	{
		key: 'transport',
		label: props.store.t('Common_Shared_46837FEBA5C4'),
		value: props.store.transport.type || '—',
	},
	{
		key: 'sessions',
		label: props.store.t('Mcp_Sessions'),
		value: props.store.transport.sessions ? props.store.t('Common_Yes') : props.store.t('Common_No'),
	},
]);

function isSelected(item) {
	return selectedEntry.value ? selectedEntry.value.key === item.key : false;
}
</script>
