<template>
	<div v-if="groups.total > 0" class="mcp-api-surface__capabilities">
		<div v-if="groups.internal.length" class="mcp-api-surface__cap-block">
			<div class="mcp-api-surface__group-label">{{ store.t('Mcp_InternalModules') }}</div>
			<details
				v-for="group in groups.internal"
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

		<div v-if="groups.external.length" class="mcp-api-surface__cap-block">
			<div class="mcp-api-surface__group-label">{{ store.t('Mcp_ExternalModules') }}</div>
			<details
				v-for="group in groups.external"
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

function formatCount(group) {
	return group.tools.length === group.total ? String(group.total) : `${group.tools.length}/${group.total}`;
}
</script>
