<script setup lang="ts">
/**
 * Area/line chart drawn as inline SVG (F-101).
 *
 * Deviation from ADR-0017 (ECharts): no chart library is installed yet and AU-1 allows only
 * echarts/vue-echarts; adding ~1 MB for one line is worse than 40 lines of SVG. Recorded in
 * docs/tasks/DECISIONS-LOG.md; swapping this file for an ECharts wrapper touches no screen.
 */
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{ points: number[]; height?: number; color?: string; fill?: boolean; label?: string }>(),
    { height: 190, color: '#37c6ff', fill: true, label: '' },
);

const W = 600;
const pad = 6;

const path = computed(() => {
    const pts = props.points;
    if (pts.length < 2) return { line: '', area: '', min: 0, max: 0 };
    const min = Math.min(...pts);
    const max = Math.max(...pts);
    const span = max - min || 1;
    const h = props.height;
    const x = (i: number) => pad + (i / (pts.length - 1)) * (W - pad * 2);
    const y = (v: number) => h - pad - ((v - min) / span) * (h - pad * 2);
    const line = pts.map((v, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join(' ');
    return {
        line,
        area: `${line} L${x(pts.length - 1).toFixed(1)},${h - pad} L${x(0).toFixed(1)},${h - pad} Z`,
        min,
        max,
    };
});

const gid = computed(() => `g-${props.color.replace('#', '')}`);
</script>

<template>
    <div>
        <svg
            :viewBox="`0 0 ${W} ${props.height}`"
            class="w-full"
            :style="{ height: `${props.height}px` }"
            preserveAspectRatio="none"
        >
            <defs>
                <linearGradient :id="gid" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" :stop-color="props.color" stop-opacity="0.35" />
                    <stop offset="100%" :stop-color="props.color" stop-opacity="0" />
                </linearGradient>
            </defs>
            <path v-if="props.fill" :d="path.area" :fill="`url(#${gid})`" />
            <path
                :d="path.line"
                fill="none"
                :stroke="props.color"
                stroke-width="1.6"
                vector-effect="non-scaling-stroke"
            />
        </svg>
        <div v-if="props.label" class="mt-1 flex justify-between text-[10.5px] text-slate-500">
            <span>{{ props.label }}</span>
            <span class="font-mono">min {{ path.min }} · max {{ path.max }}</span>
        </div>
    </div>
</template>
