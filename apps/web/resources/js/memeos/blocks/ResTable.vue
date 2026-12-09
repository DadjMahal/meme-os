<script setup lang="ts">
/**
 * A table bound to one registry resource: fetch, panel states, MOCK/LIVE badge from the server.
 * `chips` / `pills` name the columns drawn as a status chip or a 0-100 score pill; `filter` is a plain
 * text filter over the rows already received (it never changes a value).
 * Needs the `cell-<key>` slot of kit/DataTable.
 */
import { computed } from 'vue';
import { DataTable, Panel, Pill } from '../kit';
import StatusChip from '../kit/StatusChip.vue';
import { useResource } from '../data/useResource';
import type { TableData } from '../types';

const props = withDefaults(
    defineProps<{
        title: string;
        sub?: string;
        path: string;
        span?: number;
        limit?: number;
        clickable?: boolean;
        rowKey?: string;
        chips?: string[];
        pills?: string[];
        filter?: string;
    }>(),
    { sub: '', span: 12, limit: 0, clickable: false, rowKey: 'id', chips: () => [], pills: () => [], filter: '' },
);
const emit = defineEmits<{ (e: 'row', row: Record<string, unknown>): void }>();

const { data, meta, state, error } = useResource<TableData>(props.path);

const columns = computed(() => data.value?.columns ?? []);
const all = computed(() => data.value?.rows ?? []);
const rows = computed(() => {
    const q = props.filter.trim().toLowerCase();
    const hit = q === '' ? all.value : all.value.filter((r) => Object.values(r).some((v) => String(v ?? '').toLowerCase().includes(q)));
    return props.limit > 0 ? hit.slice(0, props.limit) : hit;
});
const count = computed(() => (rows.value.length === all.value.length ? `${all.value.length} rows` : `${rows.value.length} of ${all.value.length}`));
const chipSlots = computed(() => props.chips.map((key) => ({ key, slot: `cell-${key}` })));
const pillSlots = computed(() => props.pills.map((key) => ({ key, slot: `cell-${key}` })));

const text = (v: unknown): string => (v === null || v === undefined ? '' : String(v));
const isScore = (v: unknown): boolean => v !== null && v !== undefined && v !== '' && !Number.isNaN(Number(v));
</script>

<template>
    <Panel
        :title="props.title"
        :sub="props.sub || count"
        :span="props.span"
        flush
        :state="state"
        :meta="meta"
        :error="error"
        :empty="all.length === 0"
    >
        <template #act><slot name="act" /></template>
        <div v-if="$slots.top" class="border-b border-slate-800/70 px-4 py-3">
            <slot name="top" :rows="rows" />
        </div>
        <DataTable
            :columns="columns"
            :rows="rows"
            :row-key="props.rowKey"
            :clickable="props.clickable"
            @row="(r: Record<string, unknown>) => emit('row', r)"
        >
            <template v-for="c in chipSlots" :key="c.slot" #[c.slot]="{ value }">
                <StatusChip :value="text(value)" />
            </template>
            <template v-for="c in pillSlots" :key="c.slot" #[c.slot]="{ value }">
                <Pill v-if="isScore(value)" :value="Number(value)" />
                <span v-else class="italic text-slate-600">unknown</span>
            </template>
        </DataTable>
        <p v-if="all.length > 0 && rows.length === 0" class="px-4 py-3 text-[12px] text-slate-500">Nothing matches the filter.</p>
    </Panel>
</template>
