<script setup lang="ts">
/**
 * Multi-series line chart as inline SVG: grid, y ticks, legend, hover crosshair with values.
 * `independent` scales every series to its own min/max (for series with different units).
 * Same decision as AreaChart: no chart library; swapping this file touches no screen.
 */
import { computed, ref } from 'vue';

type Series = { name: string; points: [number, number][] };

const props = withDefaults(
    defineProps<{ series: Series[]; height?: number; xLabel?: string; yLabel?: string; independent?: boolean }>(),
    { height: 200, xLabel: '', yLabel: '', independent: false },
);

const COLORS = ['#37c6ff', '#8b6cff', '#2fd08c', '#f5b74f', '#fb7185'];
const W = 640;
const PAD = 6;
const colorOf = (i: number): string => COLORS[i % COLORS.length] ?? '#37c6ff';

const bounds = computed(() => {
    let x0 = Infinity;
    let x1 = -Infinity;
    let y0 = Infinity;
    let y1 = -Infinity;
    for (const s of props.series) {
        for (const p of s.points) {
            x0 = Math.min(x0, p[0]);
            x1 = Math.max(x1, p[0]);
            y0 = Math.min(y0, p[1]);
            y1 = Math.max(y1, p[1]);
        }
    }
    if (!Number.isFinite(x0) || !Number.isFinite(y0)) return { x0: 0, x1: 1, y0: 0, y1: 1 };
    if (x1 === x0) x1 = x0 + 1;
    if (y1 === y0) y1 = y0 + 1;
    return { x0, x1, y0, y1 };
});

function rangeOf(s: Series): [number, number] {
    if (!props.independent) return [bounds.value.y0, bounds.value.y1];
    const ys = s.points.map((p) => p[1]);
    if (ys.length === 0) return [0, 1];
    const lo = Math.min(...ys);
    const hi = Math.max(...ys);
    return [lo, hi === lo ? lo + 1 : hi];
}

const sx = (x: number): number => PAD + ((x - bounds.value.x0) / (bounds.value.x1 - bounds.value.x0)) * (W - PAD * 2);
const sy = (y: number, lo: number, hi: number): number =>
    props.height - PAD - ((y - lo) / (hi - lo)) * (props.height - PAD * 2);

const lines = computed(() =>
    props.series.map((s, i) => {
        const [lo, hi] = rangeOf(s);
        const d = s.points
            .map((p, j) => `${j === 0 ? 'M' : 'L'}${sx(p[0]).toFixed(1)},${sy(p[1], lo, hi).toFixed(1)}`)
            .join(' ');
        return { name: s.name, color: colorOf(i), d };
    }),
);

const fmt = (v: number): string => (Math.abs(v) >= 100 ? v.toFixed(0) : Math.abs(v) >= 10 ? v.toFixed(1) : v.toFixed(2));

const ticks = computed(() =>
    [1, 0.75, 0.5, 0.25, 0].map((t) => ({
        top: `${((PAD + (1 - t) * (props.height - PAD * 2)) / props.height) * 100}%`,
        y: PAD + (1 - t) * (props.height - PAD * 2),
        label: props.independent
            ? `${Math.round(t * 100)}%`
            : fmt(bounds.value.y0 + t * (bounds.value.y1 - bounds.value.y0)),
    })),
);

const hover = ref<number | null>(null);

function onMove(e: MouseEvent): void {
    const first = props.series[0]?.points ?? [];
    if (first.length === 0) {
        hover.value = null;
        return;
    }
    const rect = (e.currentTarget as SVGSVGElement).getBoundingClientRect();
    const px = ((e.clientX - rect.left) / Math.max(1, rect.width)) * W;
    let best = 0;
    let dist = Infinity;
    first.forEach((p, i) => {
        const d = Math.abs(sx(p[0]) - px);
        if (d < dist) {
            dist = d;
            best = i;
        }
    });
    hover.value = best;
}

const tip = computed(() => {
    const i = hover.value;
    if (i === null) return null;
    const anchor = props.series[0]?.points[i];
    if (!anchor) return null;
    return {
        x: sx(anchor[0]),
        left: `${(sx(anchor[0]) / W) * 100}%`,
        xv: anchor[0],
        rows: props.series.map((s, k) => {
            const p = s.points[i];
            return { name: s.name, color: colorOf(k), v: p ? fmt(p[1]) : 'unknown' };
        }),
    };
});
</script>

<template>
    <div>
        <div class="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-400">
            <span v-for="l in lines" :key="l.name" class="flex items-center gap-1.5">
                <span class="h-[3px] w-3 rounded-full" :style="{ background: l.color }" />{{ l.name }}
            </span>
            <span class="flex-1" />
            <span v-if="props.yLabel" class="text-[10.5px] text-slate-600">{{ props.yLabel }}</span>
        </div>

        <div class="flex gap-2">
            <div class="relative w-9 shrink-0" :style="{ height: `${props.height}px` }">
                <span
                    v-for="t in ticks"
                    :key="t.top"
                    class="absolute right-0 -translate-y-1/2 font-mono text-[9.5px] text-slate-600"
                    :style="{ top: t.top }"
                    >{{ t.label }}</span
                >
            </div>

            <div class="relative min-w-0 flex-1">
                <svg
                    :viewBox="`0 0 ${W} ${props.height}`"
                    class="block w-full"
                    :style="{ height: `${props.height}px` }"
                    preserveAspectRatio="none"
                    @mousemove="onMove"
                    @mouseleave="hover = null"
                >
                    <line
                        v-for="t in ticks"
                        :key="t.top"
                        :x1="0"
                        :x2="W"
                        :y1="t.y"
                        :y2="t.y"
                        stroke="#1e293b"
                        stroke-width="1"
                        vector-effect="non-scaling-stroke"
                    />
                    <path
                        v-for="l in lines"
                        :key="l.name"
                        :d="l.d"
                        fill="none"
                        :stroke="l.color"
                        stroke-width="1.6"
                        vector-effect="non-scaling-stroke"
                    />
                    <line
                        v-if="tip"
                        :x1="tip.x"
                        :x2="tip.x"
                        :y1="0"
                        :y2="props.height"
                        stroke="#64748b"
                        stroke-width="1"
                        stroke-dasharray="3 3"
                        vector-effect="non-scaling-stroke"
                    />
                </svg>

                <div
                    v-if="tip"
                    class="pointer-events-none absolute top-1 z-10 -translate-x-1/2 rounded-md border border-slate-700 bg-[#0b0f16]/95 px-2 py-1.5 text-[10.5px] shadow-lg"
                    :style="{ left: tip.left }"
                >
                    <div class="mb-0.5 font-mono text-slate-500">{{ props.xLabel || 'x' }} {{ tip.xv }}</div>
                    <div v-for="r in tip.rows" :key="r.name" class="flex items-center gap-1.5 whitespace-nowrap">
                        <span class="h-1.5 w-1.5 rounded-full" :style="{ background: r.color }" />
                        <span class="text-slate-400">{{ r.name }}</span>
                        <span class="ml-auto pl-3 font-mono text-slate-200">{{ r.v }}</span>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="props.xLabel" class="mt-1 pl-11 text-[10.5px] text-slate-600">{{ props.xLabel }}</div>
    </div>
</template>
