<script setup lang="ts">
/** F-105 — Wallet Intelligence: ranking on the left, the selected wallet on the right (profile, equity, hold times). */
import { ref } from 'vue';
import ResBars from '../../memeos/blocks/ResBars.vue';
import ResKv from '../../memeos/blocks/ResKv.vue';
import ResLine from '../../memeos/blocks/ResLine.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';

const props = withDefaults(defineProps<{ address?: string | null }>(), { address: null });

const selected = ref<string>(props.address ?? '');

function pick(row: Record<string, unknown>): void {
    selected.value = String(row.wallet_id ?? '');
}
</script>

<template>
    <Screen title="Wallet Intelligence" sub="Who trades well, how, and whether it can be copied. Click a wallet." active="wallets">
        <template #default="{ path }">
            <ResTable
                title="Wallet ranking"
                :path="path('wallets.ranking')"
                :span="7"
                clickable
                row-key="wallet_id"
                :pills="['copyability']"
                @row="pick"
            />
            <div :key="selected" class="space-y-3 xl:col-span-5">
                <ResKv title="Profile" :sub="selected || 'first wallet'" :path="path('wallets.profile', selected || undefined)" />
                <ResLine title="Equity curve" sub="SOL" :path="path('wallets.equity_curve', selected || undefined)" :height="170" />
                <ResBars title="Hold time" sub="trades per bucket" :path="path('wallets.hold_time_hist', selected || undefined)" mode="v" />
            </div>
        </template>
    </Screen>
</template>
