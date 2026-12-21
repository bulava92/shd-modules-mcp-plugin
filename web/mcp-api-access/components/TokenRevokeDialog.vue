<template>
	<ShdDialog
		role="auto"
		:open="Boolean(store.revokeTarget.value)"
		:title="store.t('McpSurface_RevokeConfirmTitle')"
		icon="trash"
		owner="mcp-token-revoke"
		size="sm"
		:close-label="store.t('Common_Close')"
		:closable="!isSubmitting"
		:close-on-esc="!isSubmitting"
		:close-on-backdrop="!isSubmitting"
		@close="closeDialog()"
	>
		<p class="mcp-api-surface__confirm-text">{{ confirmMessage }}</p>

		<template #footer>
			<button type="button" class="shd-btn" :disabled="isSubmitting" @click="closeDialog()">
				{{ store.t('Common_Cancel') }}
			</button>
			<button type="button" class="shd-btn shd-btn-danger" :disabled="isSubmitting" @click="confirmRevoke()">
				{{ store.t('Common_Revoke') }}
			</button>
		</template>
	</ShdDialog>
</template>

<script setup>
import { computed } from 'vue';
import ShdDialog from '@shd/host-shared/components/ShdDialog.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const confirmMessage = computed(() => {
	const name = String(props.store.revokeTarget.value?.name || '');
	return String(props.store.t('McpSurface_RevokeConfirmText')).replaceAll('{name}', name);
});

const isSubmitting = computed(() => {
	const target = props.store.revokeTarget.value;
	if (!target) return false;
	const lockKey = target.kind === 'oauth' ? `revoke-oauth:${target.id}` : `revoke-token:${target.id}`;
	return props.store.isPending(lockKey);
});

function closeDialog() {
	if (isSubmitting.value) return;
	props.store.closeRevokeDialog();
}

async function confirmRevoke() {
	const target = props.store.revokeTarget.value;
	if (!target || isSubmitting.value) return;
	const revokeUrl = target.kind === 'oauth'
		? props.store.urls.oauth_revoke_template
		: props.store.urls.token_revoke_template;
	if (!props.store.permissions.mcp_manage || !props.store.permissions.revoke || !revokeUrl) return;
	try {
		await props.store.confirmRevoke(target);
	} catch {
		// Error notification already handled in store.
	}
}
</script>
