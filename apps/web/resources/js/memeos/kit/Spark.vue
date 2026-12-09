<script setup lang="ts">
/** Tiny inline trend line for table rows (no axes, no tooltip) — F-101. */
import { computed } from 'vue';

const props = withDefaults(defineProps<{ points: number[]; color?: string; width?: number; height?: number }>(), {
    color: '#2fd08c',
    width: 84,
    height: 22,
});

const d = computed(() => {
    const p = props.points;
    if (p.length < 2) return '';
    const min = Math.min(...p);
    const max = Math.max(...p);
    const span = max - min || 1;
    return p
        .map((v, i) => {
            const x = (i / (p.length - 1)) * (props.width - 2) + 1;
            const y = props.height - 2 - ((v - min) / span) * (props.height - 4);
            return `${i === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`;
        })
        .join(' ');
});
</script>

<template>
    <svg :viewBox="`0 0 ${props.width} ${props.height}`" :width="props.width" :height="props.height">
        <path :d="d" fill="none" :stroke="props.color" stroke-width="1.3" />
    </svg>
</template>
