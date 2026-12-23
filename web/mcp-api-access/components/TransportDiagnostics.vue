<template>
	<ProfileCard class="profile-card-theme" :data-diag-state="diagnosticsState">
		<template #head>
			<div class="mcp-api-surface__card-head">
				<div class="mcp-api-surface__head-copy">
					<h2 class="mcp-api-surface__card-title">{{ store.t('Diagnostics') }}</h2>
					<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Diagnostics_Hint') }}</p>
					<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Diagnostics_ScopeBoundary') }}</p>
				</div>
			</div>
		</template>

		<div
			v-if="diagnosticsState === 'loading'"
			class="mcp-api-surface__schema-state"
			role="status"
		>
			{{ store.t('Common_Loading') }}
		</div>

		<div
			v-else-if="diagnosticsState === 'error'"
			class="shd-notice shd-notice--error shd-notice--between mcp-api-surface__alert mcp-api-surface__alert--danger"
			role="alert"
		>
			<div class="mcp-api-surface__alert-copy">
				<strong>{{ store.error.value?.message || store.t('Common_ErrorLoading') }}</strong>
			</div>
			<button
				type="button"
				class="pb-btn"
				:disabled="store.loading.value"
				@click="store.refreshAccess()"
			>
				{{ store.t('Common_Retry') }}
			</button>
		</div>

		<div
			v-else-if="diagnosticsState === 'forbidden'"
			class="shd-notice shd-notice--neutral mcp-api-surface__notice"
			role="status"
		>
			{{ store.t('Common_AccessDenied') }}
		</div>

		<div
			v-else-if="diagnosticsState === 'disabled'"
			class="shd-notice shd-notice--neutral mcp-api-surface__notice"
			role="status"
		>
			{{ store.t('Common_Disabled') }}
		</div>

		<template v-else>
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

				<p
					v-if="store.activeTokens.value.length === 0"
					class="shd-empty-state shd-empty-state--widget"
					role="status"
				>
					{{ store.t('Mcp_Diagnostics_TokenRequired') }}
				</p>

				<div class="mcp-api-surface__diag-actions">
					<button
						v-for="action in store.allowlistedDiagnostics.value"
						:key="action"
						type="button"
						class="pb-btn"
						:data-diagnostic="action"
						:aria-busy="store.isPending(`diagnostic:${action}`) ? 'true' : undefined"
						:disabled="!store.selectedDiagnosticToken.value || store.isPending(`diagnostic:${action}`)"
						@click="execute(action)"
					>
						{{ action }}
					</button>
				</div>
			</div>

			<div
				v-if="diagnosticError"
				class="shd-notice shd-notice--error shd-notice--between mcp-api-surface__alert mcp-api-surface__alert--danger"
				role="alert"
			>
				<div class="mcp-api-surface__alert-copy">
					<strong>{{ diagnosticError.message }}</strong>
				</div>
				<button
					v-if="diagnosticError.action && store.selectedDiagnosticToken.value"
					type="button"
					class="pb-btn"
					:disabled="store.isPending(`diagnostic:${diagnosticError.action}`)"
					@click="execute(diagnosticError.action)"
				>
					{{ store.t('Common_Retry') }}
				</button>
			</div>

			<div v-if="store.diagnosticResults.value.length > 0" class="mcp-api-surface__diag-results">
				<article
					v-for="result in store.diagnosticResults.value"
					:key="result.id"
					class="mcp-api-surface__diag-item"
				>
					<div class="mcp-api-surface__diag-head">
						<strong>{{ result.action }} · {{ result.tokenName }}</strong>
						<span class="mcp-api-surface__diag-duration">{{ result.duration_ms }} ms</span>
					</div>
					<p class="mcp-api-surface__card-hint">{{ store.t('Mcp_Diagnostics_ScopeBoundary') }}</p>
					<pre class="mcp-api-surface__pre">{{ formatSummary(result.summary) }}</pre>
					<div v-if="result.error" class="shd-notice shd-notice--error shd-notice--between mcp-api-surface__field-error" role="alert">
						<span>{{ result.error }}</span>
						<button
							v-if="store.selectedDiagnosticToken.value"
							type="button"
							class="pb-btn"
							:disabled="store.isPending(`diagnostic:${result.action}`)"
							@click="execute(result.action)"
						>
							{{ store.t('Common_Retry') }}
						</button>
					</div>
				</article>
			</div>
		</template>
	</ProfileCard>
</template>

<script setup>
import { computed, ref } from 'vue';
import ProfileCard from '@shd/host-shared/components/ProfileCard.vue';
import ShdListPicker from '@shd/host-shared/components/ShdListPicker.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const diagnosticError = ref(null);

const diagnosticsState = computed(() => {
	if (props.store.loading.value && !props.store.hasLoaded.value) return 'loading';
	if (props.store.error.value && !props.store.hasLoaded.value) return 'error';
	if (!props.store.permissions.diagnostics) return 'forbidden';
	if (!props.store.urls.diagnostics || props.store.allowlistedDiagnostics.value.length === 0) return 'disabled';
	return 'ready';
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
	diagnosticError.value = null;
	if (!rawValue) {
		props.store.selectDiagnosticToken(null);
		return;
	}
	props.store.selectDiagnosticToken(String(rawValue));
}

async function execute(action) {
	if (diagnosticsState.value !== 'ready') return;
	diagnosticError.value = null;
	try {
		await props.store.runDiagnostic(action);
	} catch (err) {
		diagnosticError.value = {
			action: String(action || ''),
			message: err?.message || props.store.t('Common_Error'),
		};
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
