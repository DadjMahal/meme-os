<script setup lang="ts">
/** F-103 — Market Radar: every tracked token, the newest pools, liquidity moves. A token row opens its dossier. */
import { ref } from 'vue';
import ResBars from '../../memeos/blocks/ResBars.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';

const query = ref('');

function openToken(row: Record<string, unknown>): void {
    const id = String(row.token_id ?? row.symbol ?? '');
    if (id !== '') window.location.assign(`/os/tokens/${encodeURIComponent(id)}`);
}
</script>

<template>
    <Screen title="Market Radar" sub="What is trading now. Click a token to open its dossier." active="market-radar">
        <template #actions>
            <input
                v-model="query"
                type="search"
                placeholder="Filter tokens…"
                class="w-56 rounded-md border border-slate-700 bg-[#0b0f16] px-3 py-1.5 text-[12px] text-slate-200 placeholder:text-slate-600 focus:border-[#8b6cff] focus:outline-none"
            />
        </template>
        <template #default="{ path }">
            <ResTable
                title="Tokens"
                :path="path('market.tokens')"
                :span="12"
                clickable
                row-key="token_id"
                :pills="['safety']"
                :chips="['state']"
                :filter="query"
                @row="openToken"
            />
            <ResTable title="New pools" :path="path('market.new_pools')" :span="7" row-key="pool_id" />
            <ResBars title="Liquidity changes, 1h" sub="% change" :path="path('market.liquidity_changes')" :span="5" mode="v" />
        </template>
    </Screen>
</template>
