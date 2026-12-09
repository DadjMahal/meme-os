<script setup lang="ts">
/** Horizontal bars for scores and distributions (token subscores, hold-time histogram) — F-101. */
const props = withDefaults(
    defineProps<{ items: { label: string; value: number; text?: string; color?: string }[]; max?: number }>(),
    { max: 100 },
);
</script>

<template>
    <div class="space-y-2.5">
        <div v-for="it in props.items" :key="it.label">
            <div class="flex items-center justify-between text-[11.5px] text-slate-400">
                <span>{{ it.label }}</span>
                <span class="font-mono" :style="{ color: it.color || '#94a3b8' }">{{ it.text ?? it.value }}</span>
            </div>
            <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-800">
                <div
                    class="h-full rounded-full"
                    :style="{
                        width: `${Math.min(100, (it.value / props.max) * 100)}%`,
                        background: it.color || '#8b6cff',
                    }"
                />
            </div>
        </div>
    </div>
</template>
