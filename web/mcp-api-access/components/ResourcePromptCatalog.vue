<template>
	<div
		v-if="items.length > 0"
		class="mcp-api-surface__cap-flat-list"
		:class="{ 'mcp-api-surface__cap-flat-list--prompts': isPrompts }"
	>
		<button
			v-for="item in items"
			:key="item"
			type="button"
			class="mcp-api-surface__cap-code mcp-api-surface__cap-code--block"
			:title="store.t('Common_Copy')"
			@click="store.copyText(item)"
		>
			{{ item }}
		</button>
	</div>
	<p v-else class="shd-empty-state shd-empty-state--widget">{{ store.t('Mcp_Search_Empty') }}</p>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const isPrompts = computed(() => props.store.activeCapKind.value === 'prompts');

const items = computed(() =>
	isPrompts.value ? props.store.filteredPrompts.value : props.store.filteredResources.value
);
</script>
