<script setup lang="ts">
/**
 * The global AI kill switch: state from the server, one button to pause or resume every agent.
 * The server decides who may press it; a refusal is shown as text, the state is never flipped locally.
 */
import { computed, ref } from 'vue';
import { Panel } from '../kit';
import KeyValue from '../kit/KeyValue.vue';
import { setAiPaused, type ActionResult } from '../data/actions';
import { useResource } from '../data/useResource';

type Kill = { pairs?: { k: string; v: string | null }[]; paused?: boolean };

const props = withDefaults(defineProps<{ title?: string; path: string; span?: number }>(), { title: 'Kill switch', span: 5 });
const emit = defineEmits<{ (e: 'changed'): void }>();

const { data, meta, state, error } = useResource<Kill>(props.path);
const pairs = computed(() => data.value?.pairs ?? []);
const paused = computed(() => {
    if (typeof data.value?.paused === 'boolean') return data.value.paused;
    const row = pairs.value.find((p) => /ai agents/i.test(p.k));
    return row ? /paused|stopped/i.test(row.v ?? '') : false;
});

const busy = ref(false);
const result = ref<ActionResult | null>(null);

async function toggle(): Promise<void> {
    busy.value = true;
    result.value = await setAiPaused(!paused.value);
    busy.value = false;
    if (result.value.ok) emit('changed');
}
</script>

<template>
    <Panel :title="props.title" sub="every AI agent, one switch" :span="props.span" :state="state" :meta="meta" :error="error">
        <div class="mb-3 flex items-center gap-3">
            <span class="h-2 w-2 rounded-full" :class="paused ? 'bg-rose-400' : 'bg-emerald-400'" />
            <span class="text-[13px] font-semibold text-slate-100">{{ paused ? 'AI paused' : 'AI active' }}</span>
            <span class="flex-1" />
            <button
                type="button"
                class="rounded-md px-3 py-1.5 text-[12px] font-medium disabled:opacity-50"
                :class="paused ? 'bg-emerald-400 text-[#0b0f16] hover:bg-emerald-300' : 'bg-rose-500 text-white hover:bg-rose-400'"
                :disabled="busy"
                @click="toggle"
            >
                {{ busy ? 'Sending…' : paused ? 'Resume AI' : 'Pause all AI' }}
            </button>
        </div>
        <p v-if="result" class="mb-3 text-[11.5px]" :class="result.ok ? 'text-emerald-300' : 'text-rose-300'">
            {{ result.ok ? 'Done — state reloaded from the server.' : `Not changed: ${result.message}.` }}
        </p>
        <KeyValue v-if="pairs.length > 0" :pairs="pairs" />
    </Panel>
</template>
