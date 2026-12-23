<template>
	<div class="mcp-api-surface__tokens-stack">
		<div v-if="!store.permissions.mcp_manage" class="shd-notice shd-notice--neutral shd-notice--between mcp-api-surface__notice" role="status">
			{{ store.t('McpSurface_ReadOnlyTokensNotice') }}
		</div>

		<ProfileCard class="profile-card-theme">
			<template #head>
				<div class="mcp-api-surface__card-head">
					<h2 class="mcp-api-surface__card-title">{{ store.t('Mcp_Tokens') }}</h2>
					<button
						v-if="canCreateToken"
						type="button"
						class="pb-btn primary"
						@click="store.openCreateDialog()"
					>
						{{ store.t('Mcp_Token_Create') }}
					</button>
				</div>
			</template>

			<div
				v-if="(store.loading.value && !store.hasLoaded.value) || (store.tokensLoading.value && store.tokens.value.length === 0)"
				class="mcp-api-surface__schema-state"
				role="status"
			>
				{{ store.t('Common_Loading') }}
			</div>

			<div
				v-else-if="store.tokensError.value"
				class="shd-notice shd-notice--between mcp-api-surface__alert"
				:class="tokensAlertToneClass"
				role="alert"
				:data-mcp-tokens-state="tokensForbidden ? 'forbidden' : 'unavailable'"
			>
				<div class="mcp-api-surface__alert-copy">
					<strong>{{ store.tokensError.value.message || store.t('Common_ErrorLoading') }}</strong>
					<span v-if="store.tokensError.value.status" class="mcp-api-surface__alert-code">
						HTTP {{ store.tokensError.value.status }}
					</span>
				</div>
				<button
					v-if="store.tokensError.value.retryable"
					type="button"
					class="pb-btn"
					:disabled="store.tokensLoading.value"
					@click="store.refreshTokens()"
				>
					{{ store.t('Common_Retry') }}
				</button>
			</div>

			<div
				v-else-if="store.error.value && !store.hasLoaded.value"
				class="shd-notice shd-notice--error shd-notice--between mcp-api-surface__alert mcp-api-surface__alert--danger"
				role="alert"
			>
				<div class="mcp-api-surface__alert-copy">
					<strong>{{ store.error.value.message || store.t('Common_ErrorLoading') }}</strong>
				</div>
				<button type="button" class="pb-btn" :disabled="store.loading.value" @click="store.refreshAccess()">
					{{ store.t('Common_Retry') }}
				</button>
			</div>

			<div v-else-if="store.tokens.value.length > 0" class="mcp-api-surface__token-grid">
				<article
					v-for="token in store.tokens.value"
					:key="token.id"
					class="mcp-api-surface__token"
					:class="{ 'mcp-api-surface__token--revoked': token.status === 'revoked' }"
				>
					<div class="mcp-api-surface__token-main">
						<div class="mcp-api-surface__token-identity">
							<strong>{{ token.name }}</strong>
							<span
								class="shd-badge shd-badge--sm"
								:class="token.status === 'revoked' ? 'shd-badge--danger' : 'shd-badge--success'"
							>
								{{ store.t(token.status === 'revoked' ? 'Mcp_Status_Revoked' : 'Modules_Active') }}
							</span>
							<code class="mcp-access__token-code">{{ token.prefix }}…</code>
						</div>

						<div class="mcp-api-surface__token-actions">
							<button
								v-if="store.permissions.diagnostics && store.allowlistedDiagnostics.value.length > 0 && token.status === 'active'"
								type="button"
								class="pb-btn"
								:class="{ 'is-active': isSelectedForDiag(token.id) }"
								:aria-pressed="isSelectedForDiag(token.id) ? 'true' : 'false'"
								@click="store.toggleDiagnosticToken(token.id)"
							>
								{{ store.t(isSelectedForDiag(token.id) ? 'Mcp_Diagnostics_TokenSelected' : 'Mcp_Diagnostics_SelectToken') }}
							</button>
							<button
								v-if="canRenameToken && token.status === 'active'"
								type="button"
								class="pb-btn"
								@click="startRename(token)"
							>
								{{ store.t('Common_Rename') }}
							</button>
							<button
								v-if="canRevokeToken && token.status === 'active'"
								type="button"
								class="pb-btn danger"
								:disabled="store.isPending(`revoke-token:${token.id}`)"
								@click="store.openRevokeDialog({ kind: 'token', id: token.id, name: token.name, prefix: token.prefix })"
							>
								{{ store.t('Common_Revoke') }}
							</button>
						</div>
					</div>

					<div class="mcp-api-surface__token-meta">
						<span>
							<span class="mcp-api-surface__meta-label">{{ store.t('Mcp_Created') }}:</span>
							<b>{{ store.formatDateTime(token.created_at) }}</b>
						</span>
						<span>
							<span class="mcp-api-surface__meta-label">{{ store.t('Mcp_Last_Used') }}:</span>
							<b>{{ store.formatDateTime(token.last_used_at) }}</b>
						</span>
						<span v-if="token.revoked_at">
							<span class="mcp-api-surface__meta-label">{{ store.t('Mcp_Status_Revoked') }}:</span>
							<b>{{ store.formatDateTime(token.revoked_at) }}</b>
						</span>
					</div>
				</article>
			</div>

			<p v-else class="shd-empty-state shd-empty-state--widget">{{ store.t('Mcp_Tokens_Empty') }}</p>
		</ProfileCard>

		<ProfileCard class="profile-card-theme">
			<template #head>
				<div class="mcp-api-surface__card-head">
					<h2 class="mcp-api-surface__card-title">{{ store.t('McpSurface_OAuthConnectionsHeading') }}</h2>
				</div>
			</template>

			<div
				v-if="store.loading.value && !store.hasLoaded.value && store.oauthConnections.value.length === 0"
				class="mcp-api-surface__schema-state"
				role="status"
			>
				{{ store.t('Common_Loading') }}
			</div>

			<div
				v-else-if="store.oauthError.value || (store.error.value && !store.hasLoaded.value && store.oauthConnections.value.length === 0)"
				class="shd-notice shd-notice--error shd-notice--between mcp-api-surface__alert mcp-api-surface__alert--danger"
				role="alert"
			>
				<div class="mcp-api-surface__alert-copy">
					<strong>{{ store.oauthError.value?.message || store.error.value?.message || store.t('Common_ErrorLoading') }}</strong>
				</div>
				<button type="button" class="pb-btn" :disabled="store.loading.value" @click="store.loadOauthPage(store.oauthPage.value)">
					{{ store.t('Common_Retry') }}
				</button>
			</div>

			<div v-else-if="store.oauthConnections.value.length > 0" class="mcp-api-surface__token-grid">
				<article
					v-for="conn in store.oauthConnections.value"
					:key="conn.key"
					class="mcp-api-surface__token"
					:class="{ 'mcp-api-surface__token--revoked': conn.status === 'revoked' }"
				>
					<div class="mcp-api-surface__token-main">
						<div class="mcp-api-surface__token-identity">
							<strong>{{ conn.name }}</strong>
							<span
								class="shd-badge shd-badge--sm"
								:class="conn.status === 'revoked' ? 'shd-badge--danger' : 'shd-badge--success'"
							>
								{{ store.t(conn.status === 'revoked' ? 'Mcp_Status_Revoked' : 'Modules_Active') }}
							</span>
						</div>

						<div class="mcp-api-surface__token-actions">
							<button
								v-if="canRevokeOauth && conn.status === 'active'"
								type="button"
								class="pb-btn danger"
								:disabled="store.isPending(`revoke-oauth:${conn.key}`)"
								@click="store.openRevokeDialog({ kind: 'oauth', id: conn.key, name: conn.name, resource: conn.resource })"
							>
								{{ store.t('Common_Revoke') }}
							</button>
						</div>
					</div>

					<div class="mcp-api-surface__token-meta">
						<span v-if="conn.resource">
							<span class="mcp-api-surface__meta-label">{{ store.t('Mcp_OAuth_Resource') }}:</span>
							<code>{{ conn.resource }}</code>
						</span>
						<span>
							<span class="mcp-api-surface__meta-label">{{ store.t('Mcp_Last_Used') }}:</span>
							<b>{{ store.formatDateTime(conn.last_used_at) }}</b>
						</span>
					</div>
				</article>
			</div>

			<p v-else class="shd-empty-state shd-empty-state--widget">{{ store.t('McpSurface_NoOAuthConnections') }}</p>
			<nav v-if="store.oauthPage.value > 1 || store.oauthHasMore.value">
				<button type="button" class="pb-btn" :disabled="store.oauthBusy.value || store.loading.value || store.oauthPage.value <= 1" @click="store.loadOauthPage(store.oauthPage.value - 1)">{{ store.t('Common_Back') }}</button>
				<button type="button" class="pb-btn" :disabled="store.oauthBusy.value || store.loading.value || !store.oauthHasMore.value" @click="store.loadOauthPage(store.oauthPage.value + 1)">{{ store.t('Common_Next') }}</button>
			</nav>
		</ProfileCard>

		<ShdDialog
			v-if="canRenameToken"
			role="auto"
			:open="Boolean(editingToken)"
			:title="store.t('Common_Rename')"
			icon="edit"
			owner="mcp-token-rename"
			size="sm"
			:close-label="store.t('Common_Close')"
			:closable="!isRenaming"
			:close-on-esc="!isRenaming"
			:close-on-backdrop="!isRenaming"
			focus-selector="input[name='token_rename']"
			@close="cancelRename()"
		>
			<form v-if="editingToken" id="mcpTokenRenameForm" class="mcp-api-surface__modal-form" novalidate @submit.prevent="submitRename()">
				<label class="mcp-api-surface__field">
					<span>{{ store.t('Mcp_Token_Name') }}</span>
					<input
						ref="renameInputRef"
						v-model="editingName"
						name="token_rename"
						type="text"
						class="pb-input"
						maxlength="120"
						required
						:disabled="isRenaming"
						:aria-label="store.t('Mcp_Token_Name')"
						:aria-invalid="renameError ? 'true' : undefined"
						:aria-describedby="renameError ? 'mcp-token-rename-error' : undefined"
						@input="renameError = ''"
					/>
				</label>
				<p v-if="renameError" id="mcp-token-rename-error" class="mcp-api-surface__field-error" role="alert">
					{{ renameError }}
				</p>
			</form>

			<template #footer>
				<button type="button" class="shd-btn" :disabled="isRenaming" @click="cancelRename()">
					{{ store.t('Common_Cancel') }}
				</button>
				<button
					type="submit"
					form="mcpTokenRenameForm"
					class="shd-btn shd-btn-primary"
					:disabled="isRenaming"
				>
					{{ store.t('Common_Save') }}
				</button>
			</template>
		</ShdDialog>
	</div>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue';
import ProfileCard from '@shd/host-shared/components/ProfileCard.vue';
import ShdDialog from '@shd/host-shared/components/ShdDialog.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const editingToken = ref(null);
const editingName = ref('');
const renameError = ref('');
const renameInputRef = ref(null);

const tokensForbidden = computed(() =>
	['forbidden', 'unauthorized'].includes(props.store.tokensError.value?.kind)
);
const canCreateToken = computed(() =>
	Boolean(props.store.permissions.mcp_manage && props.store.permissions.create && props.store.urls.token_create && !tokensForbidden.value)
);
const tokensAlertToneClass = computed(() =>
	['rate_limited', 'timeout', 'offline'].includes(props.store.tokensError.value?.kind)
		? 'shd-notice--warning mcp-api-surface__alert--warn'
		: 'shd-notice--error mcp-api-surface__alert--danger'
);
const canRenameToken = computed(() =>
	Boolean(props.store.permissions.mcp_manage && props.store.permissions.update && props.store.urls.token_rename_template)
);
const canRevokeToken = computed(() =>
	Boolean(props.store.permissions.mcp_manage && props.store.permissions.revoke && props.store.urls.token_revoke_template)
);
const canRevokeOauth = computed(() =>
	Boolean(props.store.permissions.mcp_manage && props.store.permissions.revoke && props.store.urls.oauth_revoke_template)
);

const isRenaming = computed(() =>
	editingToken.value ? props.store.isPending(`rename-token:${editingToken.value.id}`) : false
);

function focusRenameInput() {
	nextTick(() => {
		renameInputRef.value?.focus?.();
	});
}

function isSelectedForDiag(tokenId) {
	return String(props.store.selectedDiagnosticTokenId.value) === String(tokenId);
}

function startRename(token) {
	if (!canRenameToken.value) return;
	editingToken.value = token;
	editingName.value = String(token.name || '');
	renameError.value = '';
}

function cancelRename() {
	if (isRenaming.value) return;
	editingToken.value = null;
	editingName.value = '';
	renameError.value = '';
}

async function submitRename() {
	const token = editingToken.value;
	if (!token) return;
	if (!canRenameToken.value) {
		renameError.value = props.store.t('McpSurface_ReadOnlyTokensNotice');
		focusRenameInput();
		return;
	}
	const nextName = editingName.value.trim();
	if (!nextName) {
		renameError.value = props.store.t('Required');
		focusRenameInput();
		return;
	}
	renameError.value = '';
	try {
		await props.store.renameToken(token.id, nextName);
		editingToken.value = null;
		editingName.value = '';
	} catch (err) {
		renameError.value = err?.message || props.store.t('Common_Error');
		focusRenameInput();
	}
}
</script>
