<script setup lang="ts">
/** Facts as label/value pairs. A missing value is shown as "unknown" - never hidden, never guessed. */
const props = withDefaults(defineProps<{ pairs: { k: string; v: string | null }[]; cols?: 1 | 2 }>(), { cols: 1 });
</script>

<template>
    <dl class="grid gap-x-6 gap-y-2" :class="props.cols === 2 ? 'sm:grid-cols-2' : 'grid-cols-1'">
        <div v-for="p in props.pairs" :key="p.k" class="flex items-baseline gap-3 border-b border-slate-900/70 pb-1.5">
            <dt class="w-[42%] shrink-0 text-[11px] text-slate-500">{{ p.k }}</dt>
            <dd class="min-w-0 break-words text-[12px]" :class="p.v === null ? 'italic text-slate-600' : 'text-slate-200'">
                {{ p.v === null ? 'unknown' : p.v }}
            </dd>
        </div>
    </dl>
</template>
