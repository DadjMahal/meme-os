<script setup lang="ts">
// Generic section page: renders whatever widgets the registry lists for `sectionKey`.
// A section gets its own bespoke page only when the generic grid is no longer enough (task family F-1xx).
// Section-level actions (tasks S-001, W-008) sit above the grid and are the only bespoke parts.
import { computed, onScopeDispose, onMounted, ref } from 'vue';
import AiPauseSwitch from '../../memeos/components/AiPauseSwitch.vue';
import ResourceWidget from '../../memeos/components/ResourceWidget.vue';
import RunSampleButton from '../../memeos/components/RunSampleButton.vue';
import { useRegistry } from '../../memeos/data/useRegistry';
import MemeOsShell from '../../memeos/layouts/MemeOsShell.vue';

const props = defineProps<{ sectionKey: string }>();
const { registry } = useRegistry();
const section = computed(() => registry.value?.sections.find((s) => s.key === props.sectionKey) ?? null);

// S-001: while a run is unfinished, the runs table polls every 5 s so the row moves to completed by itself.
const pollKey = ref(0);
let timer: ReturnType<typeof setInterval> | null = null;

function startPolling(): void {
    if (timer !== null) return;
    timer = setInterval(() => {
        pollKey.value++;
    }, 5000);
}

function stopPolling(): void {
    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
}

onMounted(() => {
    if (props.sectionKey === 'simulation-lab') startPolling();
});
onScopeDispose(stopPolling);
</script>

<template>
    <MemeOsShell :title="section?.title ?? '…'" :active="sectionKey">
        <RunSampleButton v-if="sectionKey === 'simulation-lab'" />
        <AiPauseSwitch v-if="sectionKey === 'operations'" />
        <div v-if="section" class="mo-grid">
            <ResourceWidget v-for="w in section.widgets" :key="w.resource + '-' + (w.resource === 'simulations.runs' ? pollKey : 0)" :def="w" />
        </div>
        <p v-else class="mo-state">loading…</p>
    </MemeOsShell>
</template>
