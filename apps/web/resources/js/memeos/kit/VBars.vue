<script setup lang="ts">
/** Vertical bars with a zero line: negative values go down, a missing value is drawn as "n/a", never as zero. */
import { computed } from 'vue';

type Bar = { label: string; value: number | null; note?: string | null };

const props = withDefaults(defineProps<{ bars: Bar[]; height?: number }>(), { height: 170 });

const max = computed(() => Math.max(1e-9, ...props.bars.map((b) => Math.abs(b.value ?? 0))));
const zero = computed(() => (props.bars.some((b) => (b.value ?? 0) < 0) ? 50 : 0));

function box(b: Bar): Record<string, string> {
    if (b.value === null) return { bottom: `${zero.value}%`, height: '12%' };
    const share = Math.abs(b.value) / max.value;
    return b.value >= 0
        ? { bottom: `${zero.value}%`, height: `${Math.max(1.5, share * (100 - zero.value))}%` }
        : { top: `${100 - zero.value}%`, height: `${Math.max(1.5, share * zero.value)}%` };
}

function tone(b: Bar): string {
    if (b.value === null) return 'border border-dashed border-slate-600 bg-transparent';
    return b.value >= 0 ? 'bg-emerald-400/70' : 'bg-rose-400/70';
}
</script>

<template>
    <div>
        <div class="flex items-stretch gap-1.5" :style="{ height: `${props.height}px` }">
            <div
                v-for="b in props.bars"
                :key="b.label"
                class="relative min-w-0 flex-1"
                :title="b.note ? `${b.label}: ${b.note}` : b.label"
            >
                <div class="absolute inset-x-0 border-t border-slate-700/70" :style="{ bottom: `${zero}%` }" />
                <div class="absolute inset-x-[14%] rounded-sm" :class="tone(b)" :style="box(b)" />
            </div>
        </div>
        <div class="mt-1.5 flex gap-1.5">
            <div v-for="b in props.bars" :key="b.label" class="min-w-0 flex-1 text-center">
                <div class="truncate text-[10px] text-slate-500">{{ b.label }}</div>
                <div class="truncate font-mono text-[10px]" :class="b.value === null ? 'text-slate-600' : 'text-slate-300'">
                    {{ b.value === null ? 'n/a' : b.value }}
                </div>
            </div>
        </div>
    </div>
</template>
