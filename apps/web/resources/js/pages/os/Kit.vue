<script setup lang="ts">
/**
 * F-101 — /os/kit: every kit component in every state, so a new screen can be assembled without
 * guessing what a component looks like when data is missing or the role has no access.
 */
import OsShell from '../../memeos/layouts/OsShell.vue';
import { AreaChart, DataTable, Feed, HBars, KeyValue, LineChart, Meter, Panel, Pill, Spark, StatusChip, Steps, Tile, VBars } from '../../memeos/kit';
import { useRegistry } from '../../memeos/data/useRegistry';

const { registry } = useRegistry();

const columns = [
    { key: 'symbol', label: 'Token' },
    { key: 'price', label: 'Price', align: 'right' as const },
    { key: 'score', label: 'Score', align: 'right' as const },
];
const rows = [
    { symbol: 'MOONCAT', price: '0.000412', score: 78 },
    { symbol: 'RUGME', price: '0.000009', score: 6 },
];
const spark = [3, 5, 4, 7, 6, 9, 8, 12, 11, 14];
const area = [1100, 1180, 1120, 1240, 1310, 1260, 1380, 1412, 1330, 1290, 1360, 1400];
</script>

<template>
    <OsShell
        title="Component kit"
        sub="Every screen is assembled from these pieces (rule V-2). Each one is shown in all four states."
        active="kit"
        :progress="registry?.totals ?? null"
    >
        <div class="grid grid-cols-1 gap-3 xl:grid-cols-12">
            <Panel title="Panel · ready" sub="the default state" :span="6">
                <p class="text-[12px] text-slate-400">Ready panels render whatever the screen puts inside them.</p>
            </Panel>
            <Panel title="Panel · loading" :span="6" state="loading"><span /></Panel>
            <Panel title="Panel · empty" :span="4" empty empty-text="No rows for this filter."><span /></Panel>
            <Panel title="Panel · error" :span="4" state="error" error="503 from the API" />
            <Panel title="Panel · forbidden" :span="4" state="forbidden" />

            <Panel title="Tile" :span="6">
                <div class="grid grid-cols-3 gap-2">
                    <Tile label="Events / min" value="1,184" delta="feed lag 74 ms" tone="up" />
                    <Tile label="Open candidates" value="11" delta="3 awaiting simulation" tone="warn" />
                    <Tile label="Bus backlog" value="0" delta="outbox 0 · DLQ 0" tone="mut" />
                </div>
            </Panel>

            <Panel title="Pill · score bands" :span="6">
                <div class="flex flex-wrap items-center gap-2">
                    <Pill :value="84" />
                    <Pill :value="61" />
                    <Pill :value="6" />
                    <Pill :value="72" label="copy" />
                </div>
            </Panel>

            <Panel title="DataTable · sortable" :span="7" flush>
                <DataTable :columns="columns" :rows="rows" row-key="symbol" clickable />
            </Panel>

            <Panel title="Spark" :span="5">
                <div class="flex items-center gap-4">
                    <Spark :points="spark" color="#2fd08c" />
                    <Spark :points="spark.slice().reverse()" color="#ff5d7c" />
                </div>
            </Panel>

            <Panel title="AreaChart" :span="8">
                <AreaChart :points="area" :height="160" color="#37c6ff" label="events / min" />
            </Panel>

            <Panel title="HBars" :span="4">
                <HBars
                    :items="[
                        { label: 'Safety', value: 78, color: '#2fd08c' },
                        { label: 'Momentum', value: 64, color: '#ffb547' },
                        { label: 'Quality', value: 41, color: '#ff5d7c' },
                    ]"
                />
            </Panel>

            <Panel title="StatusChip" :span="4">
                <div class="flex flex-wrap items-center gap-2">
                    <StatusChip v-for="v in ['ok', 'warn', 'bad', 'stale', '—']" :key="v" :value="v" />
                </div>
            </Panel>

            <Panel title="LineChart" :span="8">
                <LineChart :series="[{ name: 'events', points: area.map((v, i) => [i, v]) }]" :height="150" />
            </Panel>

            <Panel title="VBars" :span="4">
                <VBars
                    :bars="[
                        { label: '<1m', value: 9 },
                        { label: '1-5m', value: 22 },
                        { label: '5-30m', value: 31 },
                    ]"
                    :height="150"
                />
            </Panel>

            <Panel title="Feed" :span="5" flush>
                <Feed
                    :items="[
                        { at: '09:41:12', title: 'MOONCAT · swap buy', body: '812 SOL', severity: 'info', tag: 'onchain' },
                        { at: '09:40:58', title: 'WIFHAT · swap sell', body: '96 SOL', severity: 'warn', tag: 'onchain' },
                    ]"
                />
            </Panel>

            <Panel title="KeyValue" :span="3">
                <KeyValue :pairs="[{ k: 'Mode', v: 'paper' }, { k: 'Budget', v: '$5,000' }, { k: 'Runs', v: '3' }]" />
            </Panel>

            <Panel title="Steps" :span="4">
                <Steps :steps="['accepted', 'running', 'completed']" current="running" />
            </Panel>

            <Panel title="Meter" :span="12">
                <Meter :live="7" :partial="0" :mock="32" />
            </Panel>
        </div>
    </OsShell>
</template>
