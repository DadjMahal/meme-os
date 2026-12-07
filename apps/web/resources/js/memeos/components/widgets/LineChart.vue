<script setup lang="ts">
// Dependency-free SVG line chart: enough for the shell. A charting library is a separate, reviewed decision (task F-020).
import { computed } from 'vue';
import { SERIES_COLORS, type LineData } from '../../types';

const props = defineProps<{ data: LineData }>();
const W = 600, H = 220, L = 44, R = 10, T = 10, B = 26;

const view = computed(() => {
    const pts = props.data.series.flatMap((s) => s.points);
    if (pts.length === 0) return null;
    const xs = pts.map((p) => p[0]), ys = pts.map((p) => p[1]);
    const x0 = Math.min(...xs), x1 = Math.max(...xs);
    const y0 = Math.min(0, ...ys), y1 = Math.max(...ys);
    const sx = (x: number) => L + ((x - x0) / (x1 - x0 || 1)) * (W - L - R);
    const sy = (y: number) => T + (1 - (y - y0) / (y1 - y0 || 1)) * (H - T - B);
    return {
        zero: sy(0),
        yMax: y1,
        yMin: y0,
        xMin: x0,
        xMax: x1,
        lines: props.data.series.map((s, i) => ({
            name: s.name,
            color: SERIES_COLORS[i % SERIES_COLORS.length],
            d: s.points.map((p) => `${sx(p[0]).toFixed(1)},${sy(p[1]).toFixed(1)}`).join(' '),
        })),
    };
});
</script>

<template>
    <div class="mo-chart">
        <p v-if="view === null" class="mo-state">no data</p>
        <template v-else>
            <svg :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="`${data.y_label} by ${data.x_label}`">
                <line class="axis" :x1="L" :x2="W - R" :y1="view.zero" :y2="view.zero" />
                <line class="axis" :x1="L" :x2="L" :y1="T" :y2="H - B" />
                <text :x="L - 6" :y="T + 10" text-anchor="end">{{ view.yMax }}</text>
                <text :x="L - 6" :y="H - B" text-anchor="end">{{ view.yMin }}</text>
                <text :x="L" :y="H - 8">{{ view.xMin }}</text>
                <text :x="W - R" :y="H - 8" text-anchor="end">{{ view.xMax }} {{ data.x_label }}</text>
                <polyline v-for="l in view.lines" :key="l.name" :points="l.d" fill="none" :stroke="l.color" stroke-width="1.8" />
            </svg>
            <div class="mo-legend">
                <span v-for="l in view.lines" :key="l.name"><i :style="{ background: l.color }" />{{ l.name }}</span>
                <span>y: {{ data.y_label }}</span>
            </div>
        </template>
    </div>
</template>
