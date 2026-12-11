<template>
	<ShdDialog
		role="auto"
		:open="store.createDialogOpen.value"
		:title="store.t('Mcp_Token_CreateTitle')"
		icon="plus"
		owner="mcp-token-create"
		size="sm"
		:close-label="store.t('Common_Close')"
		:closable="!isSubmitting"
		:close-on-esc="!isSubmitting"
		:close-on-backdrop="!isSubmitting"
		focus-selector="input[name='token_name']"
		@close="closeDialog()"
	>
		<div class="mcp-api-surface__modal-body">
			<template v-if="store.createdTokenSecret.value">
				<div class="shd-notice shd-notice--warning shd-notice--between mcp-api-surface__secret-notice" role="alert">
					{{ store.t('McpSurface_OneTimeSecretNotice') }}
				</div>

				<label class="mcp-api-surface__field">
					<span>{{ store.t('Mcp_Token_Value') }}</span>
					<div class="mcp-api-surface__secret-row">
						<input
							type="text"
							class="pb-input mcp-api-surface__secret-input"
							readonly
							:value="store.createdTokenSecret.value"
							:aria-label="store.t('Mcp_Token_Value')"
							@focus="$event.target.select()"
						/>
						<button
							type="button"
							class="pb-btn primary"
							@click="store.copyText(store.createdTokenSecret.value)"
						>
							{{ store.t('Common_Copy') }}
						</button>
					</div>
				</label>
			</template>

			<form v-else id="mcpTokenCreateForm" class="mcp-api-surface__modal-form" @submit.prevent="handleSubmit()">
				<label class="mcp-api-surface__field">
					<span>{{ store.t('Mcp_Token_Name') }}</span>
					<input
						v-model="tokenName"
						name="token_name"
						type="text"
						class="pb-input"
						maxlength="120"
						required
						:placeholder="store.t('McpSurface_TokenNamePlaceholder')"
						:disabled="isSubmitting"
					/>
				</label>

				<p v-if="validationError" class="mcp-api-surface__field-error" role="alert">
					{{ validationError }}
				</p>
			</form>
		</div>

		<template #footer>
			<template v-if="store.createdTokenSecret.value">
				<button type="button" class="shd-btn shd-btn-primary" @click="closeDialog()">
					{{ store.t('Common_Done') }}
				</button>
			</template>
			<template v-else>
				<button
					type="button"
					class="shd-btn"
					:disabled="isSubmitting"
					@click="closeDialog()"
				>
					{{ store.t('Common_Cancel') }}
				</button>
				<button
					type="submit"
					form="mcpTokenCreateForm"
					class="shd-btn shd-btn-primary"
					:disabled="isSubmitting"
				>
					{{ store.t('Common_Create') }}
				</button>
			</template>
		</template>
	</ShdDialog>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import ShdDialog from '@shd/host-shared/components/ShdDialog.vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const tokenName = ref('');
const validationError = ref('');
const isSubmitting = computed(() => props.store.isPending('create-token'));

function closeDialog() {
	if (isSubmitting.value) return;
	tokenName.value = '';
	validationError.value = '';
	props.store.closeCreateDialog();
}

async function handleSubmit() {
	const name = tokenName.value.trim();
	if (!name) {
		validationError.value = props.store.t('Required');
		return;
	}
	validationError.value = '';
	try {
		await props.store.createToken(name);
		tokenName.value = '';
	} catch (err) {
		validationError.value = err?.message || props.store.t('Common_Error');
	}
}

watch(
	() => props.store.createDialogOpen.value,
	(isOpen) => {
		if (isOpen) {
			tokenName.value = '';
			validationError.value = '';
		}
	},
	{ immediate: true }
);

onBeforeUnmount(() => {
	props.store.clearCreatedTokenSecret();
});
</script>
