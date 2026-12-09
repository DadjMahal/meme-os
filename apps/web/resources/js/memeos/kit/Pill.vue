<script setup lang="ts">
/** Score / copyability chip: 0-100, colour follows the band (blueprint §4). */
import { computed } from 'vue';

const props = defineProps<{ value: number; label?: string }>();

const cls = computed(() =>
    props.value >= 70
        ? 'border-emerald-400/30 bg-emerald-400/10 text-emerald-300'
        : props.value >= 45
          ? 'border-amber-400/30 bg-amber-400/10 text-amber-300'
          : 'border-rose-400/30 bg-rose-400/10 text-rose-300',
);
</script>

<template>
    <span class="inline-flex items-center gap-1 rounded border px-1.5 py-[1px] font-mono text-[11px]" :class="cls">
        <span v-if="props.label" class="text-[9px] uppercase tracking-wider opacity-70">{{ props.label }}</span>
        {{ props.value }}
    </span>
</template>
