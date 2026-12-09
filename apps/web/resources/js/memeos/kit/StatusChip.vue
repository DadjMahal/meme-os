<script setup lang="ts">
/** A status word as a coloured chip. The word comes from the server; this only picks the colour. */
import { computed } from 'vue';

const props = defineProps<{ value: string }>();

const GOOD = ['completed', 'succeeded', 'ok', 'enabled', 'pass', 'yes', 'done', 'live', 'allowed', 'healthy'];
const INFO = ['running', 'accepted', 'queued', 'replay', 'paper', 'research', 'watch', 'info', 'live_paper', 'historical'];
const WARN = ['partial', 'warn', 'warning', 'degraded', 'pending', 'review', 'candidate', 'stale'];
const BAD = ['failed', 'down', 'no', 'fail', 'blocked', 'bad', 'rejected', 'avoid', 'critical', 'deadline_exceeded'];

const cls = computed(() => {
    const v = props.value.trim().toLowerCase();
    if (GOOD.includes(v)) return 'border-emerald-400/30 bg-emerald-400/10 text-emerald-300';
    if (INFO.includes(v)) return 'border-sky-400/30 bg-sky-400/10 text-sky-300';
    if (WARN.includes(v)) return 'border-amber-400/30 bg-amber-400/10 text-amber-300';
    if (BAD.includes(v)) return 'border-rose-400/30 bg-rose-400/10 text-rose-300';
    return 'border-slate-500/25 bg-slate-500/10 text-slate-400';
});
</script>

<template>
    <span class="inline-block rounded border px-1.5 py-[1px] text-[10.5px] font-medium" :class="cls">{{
        props.value === '' ? 'unknown' : props.value
    }}</span>
</template>
