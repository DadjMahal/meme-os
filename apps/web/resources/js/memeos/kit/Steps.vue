<script setup lang="ts">
/** Horizontal lifecycle: which step a run is on. `failed` paints the current step red. */
import { computed } from 'vue';

const props = withDefaults(defineProps<{ steps: string[]; current: string; failed?: boolean }>(), { failed: false });

const at = computed(() => props.steps.indexOf(props.current));
</script>

<template>
    <ol class="flex items-center gap-2">
        <li v-for="(s, i) in props.steps" :key="s" class="flex min-w-0 flex-1 items-center gap-2">
            <span
                class="grid h-5 w-5 shrink-0 place-items-center rounded-full border text-[10px] font-semibold"
                :class="
                    i < at
                        ? 'border-emerald-400/50 bg-emerald-400/15 text-emerald-300'
                        : i === at
                          ? props.failed
                              ? 'border-rose-400/60 bg-rose-400/15 text-rose-300'
                              : 'border-[#8b6cff] bg-[#8b6cff]/20 text-[#b9a7ff]'
                          : 'border-slate-700 text-slate-600'
                "
                >{{ i + 1 }}</span
            >
            <span class="truncate text-[11.5px]" :class="i <= at ? 'text-slate-200' : 'text-slate-600'">{{ s }}</span>
            <span v-if="i < props.steps.length - 1" class="h-px flex-1" :class="i < at ? 'bg-emerald-400/40' : 'bg-slate-800'" />
        </li>
    </ol>
</template>
