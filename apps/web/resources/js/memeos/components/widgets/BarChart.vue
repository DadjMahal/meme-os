<script setup lang="ts">
// Vertical bars with a zero baseline; a null value is drawn as an "unknown" marker, never as a zero-height bar.
import { computed } from 'vue';
import type { BarsData } from '../../types';

const props = defineProps<{ data: BarsData }>();
const W = 600, H = 220, L = 44, R = 10, T = 12, B = 40;

const view = computed(() => {
    const vals = props.data.bars.map((b) => b.value).filter((v): v is number => v !== null);
    const y0 = Math.min(0, ...vals), y1 = Math.max(0, ...vals);
    const sy = (y: number) => T + (1 - (y - y0) / (y1 - y0 || 1)) * (H - T - B);
    const step = (W - L - R) / Math.max(1, props.data.bars.length);
    return {
        zero: sy(0),
        yMax: y1,
        yMin: y0,
        bars: props.data.bars.map((b, i) => ({
            ...b,
            x: L + i * step + step * 0.15,
            w: step * 0.7,
            cx: L + i * step + step / 2,
            y: b.value === null ? 0 : Math.min(sy(b.value), sy(0)),
            h: b.value === null ? 0 : Math.abs(sy(b.value) - sy(0)),
        })),
    };
});
</script>

<template>
    <div class="mo-chart">
        <svg :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="`${data.y_label} by ${data.x_label}`">
            <line class="axis" :x1="L" :x2="W - R" :y1="view.zero" :y2="view.zero" />
            <text :x="L - 6" :y="T + 8" text-anchor="end">{{ view.yMax }}</text>
            <text :x="L - 6" :y="H - B" text-anchor="end">{{ view.yMin }}</text>
            <g v-for="b in view.bars" :key="b.label">
                <rect v-if="b.value !== null" :x="b.x" :y="b.y" :width="b.w" :height="b.h" :fill="b.value < 0 ? '#f85149' : '#58a6ff'" rx="2">
                    <title>{{ b.label }}: {{ b.value }}{{ b.note ? ' — ' + b.note : '' }}</title>
                </rect>
                <text v-else :x="b.cx" :y="view.zero - 6" text-anchor="middle">?<title>{{ b.label }}: unknown{{ b.note ? ' — ' + b.note : '' }}</title></text>
                <text :x="b.cx" :y="H - B + 14" text-anchor="middle">{{ b.label }}</text>
            </g>
        </svg>
        <div class="mo-legend"><span>x: {{ data.x_label }}</span><span>y: {{ data.y_label }}</span><span>? = unknown</span></div>
    </div>
</template>
