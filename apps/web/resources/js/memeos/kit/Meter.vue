<script setup lang="ts">
/** live / partial / mock as one bar. Widths come from counts, nothing is rounded up. */
import { computed } from 'vue';

const props = defineProps<{ live: number; partial: number; mock: number }>();

const total = computed(() => Math.max(1, props.live + props.partial + props.mock));
const pct = (n: number): string => `${(n / total.value) * 100}%`;
</script>

<template>
    <div class="flex h-1.5 w-full overflow-hidden rounded-full bg-slate-800" :title="`${props.live} live · ${props.partial} partial · ${props.mock} mock`">
        <div class="h-full bg-emerald-400" :style="{ width: pct(props.live) }" />
        <div class="h-full bg-amber-300" :style="{ width: pct(props.partial) }" />
    </div>
</template>
