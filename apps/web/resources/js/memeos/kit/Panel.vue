<script setup lang="ts">
/**
 * Panel — the one container every screen is built from (F-101, blueprint §4).
 *
 * It owns the four states so no screen has to: loading / empty / error / forbidden (F-020 → F-101).
 * `source` is the resource meta from useResource; the MOCK/LIVE badge comes from there, never from a
 * client switch (ADR-0009, rule V-4: nothing "lives up" a dummy number on the client).
 */
import { computed, onScopeDispose, watch } from 'vue';
import { useOrigin } from '../data/origin';
import type { ResourceMeta } from '../types';

const props = withDefaults(
    defineProps<{
        title: string;
        sub?: string;
        state?: 'loading' | 'ready' | 'error' | 'forbidden';
        meta?: ResourceMeta | null;
        error?: string | null;
        span?: number;
        flush?: boolean;
        empty?: boolean;
        emptyText?: string;
    }>(),
    { state: 'ready', span: 4, flush: false, empty: false, emptyText: 'No data yet.' },
);

const { note, forget } = useOrigin();
const origin = computed(() => props.meta?.origin ?? 'real');
watch(
    () => props.meta?.origin,
    (next, prev) => {
        note(next);
        forget(prev);
    },
    { immediate: true },
);
onScopeDispose(() => forget(props.meta?.origin));

const badge = computed(() => {
    const source = props.meta?.source;
    if (!source) return null;
    const live = source === 'live';
    const partial = source === 'partial';
    return {
        text: live ? 'LIVE' : partial ? 'PARTIAL' : 'MOCK',
        cls: live
            ? 'border-emerald-400/30 bg-emerald-400/10 text-emerald-300'
            : partial
              ? 'border-amber-400/30 bg-amber-400/10 text-amber-300'
              : 'border-slate-400/25 bg-slate-400/10 text-slate-400',
        title: live ? 'real endpoint' : partial ? 'real endpoint, some fields dummy' : 'dummy data from a fixture',
    };
});
</script>

<template>
    <section
        class="rounded-xl border border-slate-800/80 bg-[#0e131c] shadow-[0_1px_0_rgba(255,255,255,0.03)_inset] xl:[grid-column:span_var(--span)]"
        :data-source="props.meta?.source ?? 'none'"
        :style="{ '--span': String(props.span) }"
    >
        <header class="flex items-center gap-3 border-b border-slate-800/70 px-4 py-2.5">
            <h3 class="text-[12.5px] font-semibold tracking-wide text-slate-200">{{ props.title }}</h3>
            <span v-if="props.sub" class="text-[11px] text-slate-500">{{ props.sub }}</span>
            <span class="flex-1" />
            <slot name="act" />
            <span
                v-if="origin !== 'real'"
                data-origin="synthetic"
                title="generated data (ADR-0016) — not observed on chain"
                class="rounded border border-fuchsia-400/30 bg-fuchsia-400/10 px-1.5 py-[1px] text-[9.5px] font-semibold tracking-widest text-fuchsia-300"
                >SYNTHETIC</span
            >
            <span
                v-if="badge"
                :title="badge.title"
                class="rounded border px-1.5 py-[1px] text-[9.5px] font-semibold tracking-widest"
                :class="badge.cls"
                >{{ badge.text }}</span
            >
        </header>

        <div :class="props.flush ? '' : 'p-4'">
            <div v-if="props.state === 'loading'" class="space-y-2">
                <div class="h-3 w-2/3 animate-pulse rounded bg-slate-800" />
                <div class="h-3 w-1/2 animate-pulse rounded bg-slate-800/70" />
                <div class="h-3 w-3/4 animate-pulse rounded bg-slate-800/50" />
            </div>
            <p v-else-if="props.state === 'forbidden'" class="text-[12px] text-amber-300">
                Немає доступу (no access for your role). Ask an admin for the analyst role.
            </p>
            <p v-else-if="props.state === 'error'" class="text-[12px] text-rose-300">
                Unavailable — {{ props.error || 'request failed' }}. Nothing stale is shown.
            </p>
            <p v-else-if="props.empty" class="text-[12px] text-slate-500">{{ props.emptyText }}</p>
            <slot v-else />
        </div>
    </section>
</template>
