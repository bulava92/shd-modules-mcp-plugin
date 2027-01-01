<template>
	<div v-if="groups.total > 0" class="mcp-api-surface__capabilities">
		<div v-for="section in sections" :key="section.key" class="mcp-api-surface__cap-block">
			<div class="mcp-api-surface__group-label">{{ store.t(section.labelKey) }}</div>
			<details
				v-for="group in section.list"
				:key="group.name"
				class="mcp-api-surface__cap-details"
			>
				<summary>
					<span>{{ group.label }}</span>
					<b>{{ formatCount(group) }}</b>
				</summary>
				<div class="mcp-api-surface__cap-items">
					<button
						v-for="tool in group.tools"
						:key="tool"
						type="button"
						class="mcp-api-surface__cap-code"
						:title="store.t('Common_Copy')"
						@click="store.copyText(tool)"
					>
						{{ tool }}
					</button>
				</div>
			</details>
		</div>
	</div>
	<p v-else class="shd-empty-state shd-empty-state--widget">{{ store.t('Mcp_Search_Empty') }}</p>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const groups = computed(() => props.store.filteredToolGroups.value);

const sections = computed(() => [
	{ key: 'internal', labelKey: 'Mcp_InternalModules', list: groups.value.internal },
	{ key: 'external', labelKey: 'Mcp_ExternalModules', list: groups.value.external },
].filter((section) => section.list.length));

function formatCount(group) {
	return group.tools.length === group.total ? String(group.total) : `${group.tools.length}/${group.total}`;
}
</script>
