<script setup lang="ts">
/** F-104 — Token Research: facts about one token, its subscores and the first hour on one timeline. */
import { computed } from 'vue';
import ResBars from '../../memeos/blocks/ResBars.vue';
import ResKv from '../../memeos/blocks/ResKv.vue';
import ResLine from '../../memeos/blocks/ResLine.vue';
import Screen from '../../memeos/blocks/Screen.vue';

const props = withDefaults(defineProps<{ mint?: string | null }>(), { mint: null });

const id = computed(() => props.mint ?? undefined);
const label = computed(() => props.mint ?? 'demo token');
</script>

<template>
    <Screen title="Token Research" :sub="`Dossier — ${label}. Facts, scores and history; unknown stays unknown.`" active="tokens">
        <template #actions>
            <a href="/os/market-radar" class="rounded-md border border-slate-700 px-3 py-1.5 text-[12px] text-slate-300 hover:border-slate-500"
                >← Market Radar</a
            >
        </template>
        <template #default="{ path }">
            <ResKv title="Dossier" :sub="label" :path="path('tokens.dossier', id)" :span="7" :cols="2" />
            <ResBars title="Subscores" sub="0–100, higher is better" :path="path('tokens.subscores', id)" :span="5" mode="h" :max="100" />
            <ResLine title="Timeline" sub="price, liquidity, holders" :path="path('tokens.timeline', id)" :span="12" :height="240" />
        </template>
    </Screen>
</template>
