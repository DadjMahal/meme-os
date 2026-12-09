<script setup lang="ts">
/** One stat tile: label, big value, delta line with a state colour (blueprint §4). */
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{ label: string; value: string; delta?: string; tone?: 'up' | 'dn' | 'warn' | 'mut' }>(),
    { delta: '', tone: 'mut' },
);

const cls = computed(
    () =>
        ({
            up: 'text-emerald-400',
            dn: 'text-rose-400',
            warn: 'text-amber-300',
            mut: 'text-slate-500',
        })[props.tone],
);
</script>

<template>
    <div class="rounded-lg border border-slate-800/70 bg-[#0b0f16] px-3.5 py-3">
        <div class="text-[10.5px] font-medium uppercase tracking-wider text-slate-500">{{ props.label }}</div>
        <div class="mt-1 text-[22px] font-semibold leading-none text-slate-100">{{ props.value }}</div>
        <div class="mt-1.5 text-[11px]" :class="cls">{{ props.delta || '\u00a0' }}</div>
    </div>
</template>
