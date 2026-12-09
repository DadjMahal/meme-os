<script setup lang="ts">
/** Bars bound to one registry resource. `mode="h"` for scores and shares, `mode="v"` for signed values. */
import { computed } from 'vue';
import { HBars, Panel } from '../kit';
import VBars from '../kit/VBars.vue';
import { useResource } from '../data/useResource';
import type { BarsData } from '../types';

const props = withDefaults(
    defineProps<{ title: string; sub?: string; path: string; span?: number; mode?: 'h' | 'v'; max?: number }>(),
    { sub: '', span: 6, mode: 'h', max: 0 },
);

const { data, meta, state, error } = useResource<BarsData>(props.path);
const bars = computed(() => data.value?.bars ?? []);
const top = computed(() => (props.max > 0 ? props.max : Math.max(1, ...bars.value.map((b) => Math.abs(b.value ?? 0)))));
const items = computed(() =>
    bars.value.map((b) => ({
        label: b.note ? `${b.label} · ${b.note}` : b.label,
        value: Math.abs(b.value ?? 0),
        text: b.value === null ? 'n/a' : String(b.value),
        color: b.value === null ? '#475569' : b.value < 0 ? '#fb7185' : '#8b6cff',
    })),
);
</script>

<template>
    <Panel :title="props.title" :sub="props.sub || data?.y_label || ''" :span="props.span" :state="state" :meta="meta" :error="error" :empty="bars.length === 0">
        <HBars v-if="props.mode === 'h'" :items="items" :max="top" />
        <VBars v-else :bars="bars" />
    </Panel>
</template>
