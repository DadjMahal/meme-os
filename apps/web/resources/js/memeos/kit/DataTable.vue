<script setup lang="ts">
/**
 * Sortable table used by Radar, wallets, runs and services (F-101).
 * Sorting is local and stable; a screen that needs filters keeps them in the query string (F-103).
 */
import { computed, ref } from 'vue';

type Col = { key: string; label: string; align?: 'left' | 'right'; mono?: boolean };
type Row = Record<string, unknown>;

const props = withDefaults(
    defineProps<{ columns: Col[]; rows: Row[]; rowKey?: string; clickable?: boolean }>(),
    { rowKey: 'id', clickable: false },
);
const emit = defineEmits<{ (e: 'row', row: Row): void }>();

const sortKey = ref<string | null>(null);
const dir = ref<1 | -1>(1);

function sortBy(key: string): void {
    if (sortKey.value === key) dir.value = dir.value === 1 ? -1 : 1;
    else {
        sortKey.value = key;
        dir.value = 1;
    }
}

const sorted = computed(() => {
    if (!sortKey.value) return props.rows;
    const key = sortKey.value;
    return [...props.rows].sort((a, b) => {
        const av = a[key];
        const bv = b[key];
        const an = Number(av);
        const bn = Number(bv);
        const numeric = av !== '' && bv !== '' && !Number.isNaN(an) && !Number.isNaN(bn);
        const cmp = numeric ? an - bn : String(av).localeCompare(String(bv));
        return cmp * dir.value;
    });
});
</script>

<template>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-[12px]">
            <thead>
                <tr class="border-b border-slate-800/80">
                    <th
                        v-for="c in props.columns"
                        :key="c.key"
                        class="cursor-pointer select-none px-3 py-2 text-[10.5px] font-semibold uppercase tracking-wider text-slate-500 hover:text-slate-300"
                        :class="c.align === 'right' ? 'text-right' : 'text-left'"
                        @click="sortBy(c.key)"
                    >
                        {{ c.label }}
                        <span v-if="sortKey === c.key" class="text-slate-400">{{ dir === 1 ? '▲' : '▼' }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="(row, i) in sorted"
                    :key="String(row[props.rowKey] ?? i)"
                    class="border-b border-slate-900/70 last:border-0"
                    :class="props.clickable ? 'cursor-pointer hover:bg-slate-800/30' : ''"
                    @click="props.clickable && emit('row', row)"
                >
                    <td
                        v-for="c in props.columns"
                        :key="c.key"
                        class="whitespace-nowrap px-3 py-2 text-slate-300"
                        :class="[
                            c.align === 'right' ? 'text-right tabular-nums' : 'text-left',
                            c.mono ? 'font-mono text-[11.5px]' : '',
                        ]"
                    >
                        <slot :name="`cell-${c.key}`" :row="row" :value="row[c.key]">{{ row[c.key] }}</slot>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
