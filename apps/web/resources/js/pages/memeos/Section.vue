<script setup lang="ts">
// Generic section page: renders whatever widgets the registry lists for `sectionKey`.
// A section gets its own bespoke page only when the generic grid is no longer enough (task family F-1xx).
import { computed } from 'vue';
import ResourceWidget from '../../memeos/components/ResourceWidget.vue';
import { useRegistry } from '../../memeos/data/useRegistry';
import MemeOsShell from '../../memeos/layouts/MemeOsShell.vue';

const props = defineProps<{ sectionKey: string }>();
const { registry } = useRegistry();
const section = computed(() => registry.value?.sections.find((s) => s.key === props.sectionKey) ?? null);
</script>

<template>
    <MemeOsShell :title="section?.title ?? '…'" :active="sectionKey">
        <div v-if="section" class="mo-grid">
            <ResourceWidget v-for="w in section.widgets" :key="w.resource" :def="w" />
        </div>
        <p v-else class="mo-state">loading…</p>
    </MemeOsShell>
</template>
