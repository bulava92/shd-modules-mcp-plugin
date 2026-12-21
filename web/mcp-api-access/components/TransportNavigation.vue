<template>
	<nav class="mcp-api-surface__nav" :aria-label="store.t('Mcp_Access_Title')">
		<div class="shd-tabs mcp-api-surface__tabs" role="tablist" :aria-label="store.t('Mcp_Access_Title')">
			<button
				v-for="(tab, index) in tabs"
				:id="`mcp-tab-${tab.id}`"
				:key="tab.id"
				ref="tabButtons"
				type="button"
				role="tab"
				class="pb-btn mcp-api-surface__tab"
				:class="{ 'is-active': store.activeTab.value === tab.id }"
				:aria-selected="store.activeTab.value === tab.id ? 'true' : 'false'"
				:aria-controls="`mcp-panel-${tab.id}`"
				:tabindex="store.activeTab.value === tab.id ? 0 : -1"
				:data-mcp-tab="tab.id"
				@click="store.setActiveTab(tab.id)"
				@keydown="onTabKeydown($event, index)"
			>
				<span>{{ tab.label }}</span>
				<span v-if="tab.count !== null" class="shd-badge shd-badge--neutral shd-badge--sm mcp-api-surface__count-pill">{{ tab.count }}</span>
			</button>
		</div>
	</nav>
</template>

<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
	store: { type: Object, required: true },
});

const tabButtons = ref([]);

const tabs = computed(() => [
	{
		id: 'connection',
		label: props.store.t('Mcp_Tab_Connection'),
		count: props.store.endpointEntries.value.length || null,
	},
	{
		id: 'tokens',
		label: props.store.t('Mcp_Tokens'),
		count: props.store.tokens.value.length,
	},
	{
		id: 'capabilities',
		label: props.store.t('Mcp_Capabilities'),
		count: props.store.capabilities.tools_count,
	},
]);

function isRtl(element) {
	if (element && typeof element.closest === 'function') {
		const dirHost = element.closest('[dir]');
		if (dirHost) {
			const dirAttr = String(dirHost.getAttribute('dir') || '').toLowerCase();
			if (dirAttr === 'rtl') return true;
			if (dirAttr === 'ltr') return false;
		}
	}
	if (typeof document !== 'undefined') {
		const rootDir = String(document.documentElement?.getAttribute('dir') || document.dir || '').toLowerCase();
		if (rootDir === 'rtl') return true;
		if (rootDir === 'ltr') return false;
	}
	if (element && typeof window !== 'undefined' && typeof window.getComputedStyle === 'function') {
		return window.getComputedStyle(element).direction === 'rtl';
	}
	return false;
}

function onTabKeydown(event, index) {
	const count = tabs.value.length;
	if (!count) return;
	const rtl = isRtl(event.currentTarget);
	let nextIndex = -1;
	if (event.key === 'ArrowRight') nextIndex = (index + (rtl ? -1 : 1) + count) % count;
	else if (event.key === 'ArrowLeft') nextIndex = (index + (rtl ? 1 : -1) + count) % count;
	else if (event.key === 'Home') nextIndex = 0;
	else if (event.key === 'End') nextIndex = count - 1;
	if (nextIndex < 0) return;

	event.preventDefault();
	const nextTab = tabs.value[nextIndex];
	if (!nextTab) return;
	props.store.setActiveTab(nextTab.id);
	const button = tabButtons.value?.[nextIndex];
	if (button && typeof button.focus === 'function') {
		button.focus();
	}
}
</script>
