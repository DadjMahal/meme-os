<script setup lang="ts">
/** A line chart bound to one registry resource (all series of the resource, with legend and hover). */
import { computed } from 'vue';
import { Panel } from '../kit';
import LineChart from '../kit/LineChart.vue';
import { useResource } from '../data/useResource';
import type { LineData } from '../types';

const props = withDefaults(
    defineProps<{ title: string; sub?: string; path: string; span?: number; height?: number; independent?: boolean }>(),
    { sub: '', span: 6, height: 200, independent: false },
);

const { data, meta, state, error } = useResource<LineData>(props.path);
const series = computed(() => data.value?.series ?? []);
</script>

<template>
    <Panel :title="props.title" :sub="props.sub" :span="props.span" :state="state" :meta="meta" :error="error" :empty="series.length === 0">
        <LineChart
            :series="series"
            :height="props.height"
            :x-label="data?.x_label ?? ''"
            :y-label="data?.y_label ?? ''"
            :independent="props.independent"
        />
    </Panel>
</template>
