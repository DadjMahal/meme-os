<script setup lang="ts">
/**
 * F-107 — Simulation Lab: start a paper run, watch it move through its lifecycle, compare the result.
 * The runs table is the live resource; after a launch the blocks are re-mounted so the state shown is
 * always what the server returned.
 */
import { computed, ref } from 'vue';
import ResLine from '../../memeos/blocks/ResLine.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';
import Steps from '../../memeos/kit/Steps.vue';
import { startSampleRun, type ActionResult } from '../../memeos/data/actions';
import { useResource } from '../../memeos/data/useResource';
import type { TableData } from '../../memeos/types';

const LIFECYCLE = ['queued', 'accepted', 'running', 'completed'];

const busy = ref(false);
const result = ref<ActionResult | null>(null);
const reload = ref(0);

// S-011/S-012: the curve and the comparison are about ONE run. They follow the newest run the server lists,
// which is the same table the user is looking at; before any run exists they are simply empty.
const runs = useResource<TableData>('/simulations');
const latestId = computed(() => String(runs.data.value?.rows?.[0]?.run_id ?? ''));

async function launch(): Promise<void> {
    busy.value = true;
    result.value = await startSampleRun();
    busy.value = false;
    reload.value += 1;
    for (const ms of [2000, 5000, 10000]) {
        window.setTimeout(() => {
            reload.value += 1;
            void runs.reload();
        }, ms);
    }
}

const status = (row: Record<string, unknown> | undefined): string => String(row?.status ?? '');
const step = (row: Record<string, unknown> | undefined): string => (status(row) === 'failed' ? 'running' : status(row));
</script>

<template>
    <Screen title="Simulation Lab" sub="Paper only. A run replays recorded events; the same input gives the same result hash." active="simulation-lab">
        <template #actions>
            <span v-if="result" class="text-[11.5px]" :class="result.ok ? 'text-emerald-300' : 'text-rose-300'">
                {{ result.ok ? 'Run accepted' : `Not started: ${result.message}` }}
            </span>
            <button
                type="button"
                class="rounded-md bg-[#8b6cff] px-3 py-1.5 text-[12px] font-medium text-[#0b0f16] hover:bg-[#9d81ff] disabled:opacity-50"
                :disabled="busy"
                @click="launch"
            >
                {{ busy ? 'Starting…' : 'New paper run' }}
            </button>
        </template>
        <template #default="{ path }">
            <ResTable
                :key="`runs-${reload}`"
                title="Runs"
                :path="path('simulations.runs')"
                :span="12"
                row-key="run_id"
                :chips="['status', 'environment']"
            >
                <template #top="{ rows }">
                    <div class="mb-2 text-[11px] text-slate-500">
                        Latest run
                        <span class="font-mono text-slate-300">{{ String(rows[0]?.run_id ?? '—') }}</span>
                        <span v-if="status(rows[0]) === 'failed'" class="text-rose-300"> · failed</span>
                    </div>
                    <Steps :steps="LIFECYCLE" :current="step(rows[0])" :failed="status(rows[0]) === 'failed'" />
                </template>
            </ResTable>
            <ResLine
                title="Latency curve"
                sub="what the edge is worth when we are late"
                :path="path('simulations.latency_curve', latestId || undefined)"
                :span="6"
                independent
            />
            <ResTable
                title="Strategy vs baseline vs source"
                :path="path('simulations.comparison', latestId || undefined)"
                :span="6"
                row-key="metric"
            />
        </template>
    </Screen>
</template>
