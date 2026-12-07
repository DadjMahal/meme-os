<script setup lang="ts">
// One widget = one UI resource. Frame, badges and loading/error states are identical for every widget,
// so "is this real data?" is answered the same way everywhere on screen.
import { computed } from 'vue';
import { resolvePath } from '../data/api';
import { useResource } from '../data/useResource';
import { KIND_LABEL, type WidgetDef } from '../types';
import BarChart from './widgets/BarChart.vue';
import DataTable from './widgets/DataTable.vue';
import ItemList from './widgets/ItemList.vue';
import KeyValue from './widgets/KeyValue.vue';
import LineChart from './widgets/LineChart.vue';
import StatTiles from './widgets/StatTiles.vue';

const props = defineProps<{ def: WidgetDef; params?: Record<string, string> }>();
const { state, data, meta, error } = useResource<any>(() => resolvePath(props.def.path, props.params));
const body = { stat_tiles: StatTiles, table: DataTable, line: LineChart, bars: BarChart, list: ItemList, kv: KeyValue };
// Before the response arrives the registry status is the best knowledge; afterwards the server's meta wins.
const source = computed(() => meta.value?.source ?? props.def.status);
</script>

<template>
    <section class="mo-w" :class="source" :style="{ gridColumn: `span ${def.span}` }">
        <header class="mo-w-head">
            <h2>{{ def.title }}</h2>
            <span class="mo-badge">{{ KIND_LABEL[meta?.kind ?? def.kind] }}</span>
            <span class="mo-badge" :class="source">{{ source.toUpperCase() }}</span>
        </header>
        <div class="mo-w-body">
            <p v-if="state === 'loading'" class="mo-state">loading…</p>
            <p v-else-if="state === 'forbidden'" class="mo-state denied">немає доступу — your role cannot read this resource</p>
            <p v-else-if="state === 'error'" class="mo-state error">unavailable — {{ error }}</p>
            <component :is="body[def.widget]" v-else :data="data" />
        </div>
        <footer class="mo-w-foot">
            <span>{{ def.resource }}</span>
            <span v-if="source === 'mock'">dummy data · goes live in phase {{ def.phase }}<template v-if="def.task"> · {{ def.task }}</template></span>
            <span v-else>as of {{ meta?.as_of ?? 'unknown' }}</span>
            <span v-if="meta?.confidence != null">confidence {{ meta.confidence }}</span>
            <span v-if="meta?.notes && source !== 'mock'">{{ meta.notes }}</span>
        </footer>
    </section>
</template>
