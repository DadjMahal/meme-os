<script setup lang="ts">
/** A list of dated notes: alerts, AI findings, checklist items. Severity only picks the dot colour. */
type Item = { title: string; body?: string | null; tag?: string | null; severity?: string | null; at?: string | null };

const props = withDefaults(defineProps<{ items: Item[]; limit?: number }>(), { limit: 0 });

const dot = (s: string | null | undefined): string =>
    s === 'bad' || s === 'critical' ? 'bg-rose-400' : s === 'warn' || s === 'warning' ? 'bg-amber-300' : 'bg-sky-400';

const when = (at: string | null | undefined): string => (!at ? '' : at.length > 10 ? at.slice(11, 16) : at);
</script>

<template>
    <div class="divide-y divide-slate-900/80">
        <div v-for="(it, i) in props.limit > 0 ? props.items.slice(0, props.limit) : props.items" :key="i" class="px-4 py-2.5">
            <div class="flex items-center gap-2">
                <span class="h-1.5 w-1.5 shrink-0 rounded-full" :class="dot(it.severity)" />
                <b class="min-w-0 truncate text-[12px] text-slate-200">{{ it.title }}</b>
                <span
                    v-if="it.tag"
                    class="rounded border border-slate-700 px-1 text-[9.5px] uppercase tracking-wider text-slate-500"
                    >{{ it.tag }}</span
                >
                <span class="flex-1" />
                <span class="font-mono text-[10px] text-slate-600">{{ when(it.at) }}</span>
            </div>
            <p v-if="it.body" class="mt-1 pl-3.5 text-[11.5px] leading-snug text-slate-500">{{ it.body }}</p>
        </div>
    </div>
</template>
