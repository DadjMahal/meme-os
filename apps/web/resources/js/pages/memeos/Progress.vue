<script setup lang="ts">
// Build progress = the registry itself, so this page cannot drift from what the screens really show.
import { computed } from 'vue';
import { percentLive, useRegistry } from '../../memeos/data/useRegistry';
import MemeOsShell from '../../memeos/layouts/MemeOsShell.vue';

const { registry } = useRegistry();
const byPhase = computed(() => {
    if (!registry.value) return [];
    const widgets = registry.value.sections.flatMap((s) => s.widgets);
    return Object.entries(registry.value.phases).map(([phase, name]) => {
        const mine = widgets.filter((w) => String(w.phase) === phase);
        return { phase, name, total: mine.length, live: mine.filter((w) => w.status === 'live').length, partial: mine.filter((w) => w.status === 'partial').length };
    });
});
</script>

<template>
    <MemeOsShell title="Build progress" active="progress">
        <div v-if="registry" class="mo-grid">
            <section class="mo-w" style="grid-column: span 12">
                <header class="mo-w-head"><h2>Real data coverage by phase</h2><span class="mo-badge live">LIVE</span></header>
                <div class="mo-w-body">
                    <div class="mo-tiles">
                        <div class="mo-tile ok"><span>All widgets</span><b>{{ percentLive(registry.totals) }}<small>% live</small></b><em>{{ registry.totals.live }} live · {{ registry.totals.partial }} partial · {{ registry.totals.mock }} mock</em></div>
                        <div v-for="p in byPhase" :key="p.phase" class="mo-tile" :class="p.total > 0 && p.live === p.total ? 'ok' : 'unknown'">
                            <span>Phase {{ p.phase }} · {{ p.name }}</span>
                            <b>{{ p.live }}/{{ p.total }}<small>live</small></b>
                            <em v-if="p.partial">{{ p.partial }} partial</em>
                        </div>
                    </div>
                </div>
            </section>
            <section v-for="s in registry.sections" :key="s.key" class="mo-w" style="grid-column: span 6">
                <header class="mo-w-head"><h2>{{ s.title }}</h2><span class="mo-pct">{{ s.progress.live }}/{{ s.progress.total }} live</span></header>
                <div class="mo-w-body">
                    <table class="mo-table">
                        <thead><tr><th>Widget</th><th>Resource</th><th>Status</th><th class="r">Phase</th><th>Task</th></tr></thead>
                        <tbody>
                            <tr v-for="w in s.widgets" :key="w.resource">
                                <td>{{ w.title }}</td>
                                <td>{{ w.resource }}</td>
                                <td><span class="mo-badge" :class="w.status">{{ w.status.toUpperCase() }}</span></td>
                                <td class="r">{{ w.phase }}</td>
                                <td>{{ w.task ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
        <p v-else class="mo-state">loading…</p>
    </MemeOsShell>
</template>
