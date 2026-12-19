<template>
	<ProfileCard v-if="store.allowlistedDiagnostics.value.length > 0" class="profile-card-theme">
		<template #head>
			<div class="mcp-api-surface__card-head">
				<div class="mcp-api-surface__head-copy">
					<h2 class="mcp-api-surface__card-title">{{ store.t('Diagnostics') }}</h2>
					<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Diagnostics_Hint') }}</p>
					<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Diagnostics_ScopeBoundary') }}</p>
				</div>
			</div>
		</template>

		<div class="mcp-api-surface__diag-controls">
			<div class="mcp-api-surface__diag-token-select">
				<span class="mcp-api-surface__meta-label">{{ store.t('McpSurface_SelectTokenForDiag') }}</span>
				<ShdListPicker
					:model-value="selectedTokenValue"
					:options="tokenPickerOptions"
					:placeholder="store.t('McpSurface_SelectTokenForDiag')"
					:label="store.t('McpSurface_SelectTokenForDiag')"
					:searchable="store.activeTokens.value.length > 5"
					:disabled="store.activeTokens.value.length === 0"
					name="mcp_diag_token"
					@update:model-value="onSelectToken"
				/>
			</div>

			<div class="mcp-api-surface__diag-actions">
				<button
					v-for="action in store.allowlistedDiagnostics.value"
					:key="action"
					type="button"
					class="pb-btn"
					:data-diagnostic="action"
					:disabled="!store.selectedDiagnosticToken.value || store.isPending(`diagnostic:${action}`)"
					@click="execute(action)"
				>
					{{ action }}
				</button>
			</div>
		</div>

		<div v-if="store.diagnosticResults.value.length > 0" class="mcp-api-surface__diag-results">
			<article
				v-for="result in store.diagnosticResults.value"
				:key="result.id"
				class="mcp-api-surface__diag-item"
			>
				<div class="mcp-api-surface__diag-head">
					<strong>{{ result.action }} · {{ result.tokenName }} · {{ result.status }}</strong>
					<span class="mcp-api-surface__diag-duration">{{ result.duration_ms }} ms</span>
				</div>
				<pre class="mcp-api-surface__pre">{{ formatSummary(result.summary) }}</pre>
				<div v-if="result.error" class="mcp-api-surface__field-error">{{ result.error }}</div>
			</article>
		</div>
	</ProfileCard>
</template>

<script setup>
import { computed } from 'vue';
import ProfileCard from '@shd/host-shared/components/ProfileCard.vue';
import ShdListPicker from '@shd/host-shared/components/ShdListPicker.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const selectedTokenValue = computed(() =>
	props.store.selectedDiagnosticTokenId.value ? String(props.store.selectedDiagnosticTokenId.value) : ''
);

const tokenPickerOptions = computed(() => [
	{ value: '', label: props.store.t('McpSurface_SelectTokenForDiag') },
	...props.store.activeTokens.value.map((token) => ({
		value: String(token.id),
		label: `${token.name} (${token.prefix}…)`,
	})),
]);

function onSelectToken(rawValue) {
	if (!rawValue) {
		props.store.selectDiagnosticToken(null);
		return;
	}
	props.store.selectDiagnosticToken(Number(rawValue));
}

async function execute(action) {
	try {
		await props.store.runDiagnostic(action);
	} catch {
		// Error notification already handled in store.
	}
}

function formatSummary(summary) {
	try {
		return JSON.stringify(summary || {}, null, 2);
	} catch {
		return '{}';
	}
}
</script>
