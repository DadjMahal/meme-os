<script setup lang="ts">
/** Stat tiles bound to one registry resource, inside a panel so the MOCK/LIVE badge stays visible. */
import { computed } from 'vue';
import { Panel, Tile } from '../kit';
import { useResource } from '../data/useResource';
import type { TilesData } from '../types';

const props = withDefaults(defineProps<{ title: string; sub?: string; path: string; span?: number }>(), { sub: '', span: 12 });

const { data, meta, state, error } = useResource<TilesData>(props.path);
const tiles = computed(() => data.value?.tiles ?? []);

const tone = (s: string): 'up' | 'dn' | 'warn' | 'mut' => (s === 'ok' ? 'up' : s === 'warn' ? 'warn' : s === 'bad' ? 'dn' : 'mut');
const value = (t: { value: string | null; unit: string | null }): string =>
    t.value === null ? 'unknown' : t.unit ? `${t.value} ${t.unit}` : t.value;
</script>

<template>
    <Panel :title="props.title" :sub="props.sub" :span="props.span" :state="state" :meta="meta" :error="error" :empty="tiles.length === 0">
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <Tile v-for="t in tiles" :key="t.label" :label="t.label" :value="value(t)" :delta="t.hint ?? ''" :tone="tone(t.state)" />
        </div>
    </Panel>
</template>
