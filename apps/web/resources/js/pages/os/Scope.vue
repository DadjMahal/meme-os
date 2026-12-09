<script setup lang="ts">
/**
 * F-114 — Scope & Progress: the whole product on one page, counted from the UI registry the server sends.
 * Nothing here is typed by hand: a widget is live when its endpoint is real, and only then.
 */
import Screen from '../../memeos/blocks/Screen.vue';
import { DataTable, Panel, Tile } from '../../memeos/kit';
import Meter from '../../memeos/kit/Meter.vue';
import StatusChip from '../../memeos/kit/StatusChip.vue';
import type { Registry } from '../../memeos/types';

const COLUMNS = [
    { key: 'section', label: 'Section' },
    { key: 'widget', label: 'Widget' },
    { key: 'resource', label: 'Resource', mono: true },
    { key: 'kind', label: 'Data kind' },
    { key: 'phase', label: 'Phase' },
    { key: 'task', label: 'Task', mono: true },
    { key: 'status', label: 'Status' },
];

const share = (live: number, total: number): string => (total === 0 ? '0%' : `${Math.round((live / total) * 100)}%`);

function phases(reg: Registry): { key: string; name: string; live: number; partial: number; mock: number; total: number }[] {
    const out = new Map<string, { key: string; name: string; live: number; partial: number; mock: number; total: number }>();
    for (const [key, name] of Object.entries(reg.phases)) out.set(key, { key, name, live: 0, partial: 0, mock: 0, total: 0 });
    for (const s of reg.sections) {
        for (const w of s.widgets) {
            const key = String(w.phase);
            const row = out.get(key) ?? { key, name: `Phase ${key}`, live: 0, partial: 0, mock: 0, total: 0 };
            row[w.status] += 1;
            row.total += 1;
            out.set(key, row);
        }
    }
    return [...out.values()].sort((a, b) => Number(a.key) - Number(b.key));
}

function widgets(reg: Registry): Record<string, unknown>[] {
    return reg.sections.flatMap((s) =>
        s.widgets.map((w) => ({
            id: `${s.key}/${w.resource}`,
            section: s.title,
            widget: w.title,
            resource: w.resource,
            kind: w.kind,
            phase: `${w.phase} · ${reg.phases[String(w.phase)] ?? ''}`,
            task: w.task ?? '',
            status: w.status,
        })),
    );
}
</script>

<template>
    <Screen title="Scope & Progress" sub="Everything the product will show, and how much of it already runs on a real endpoint." active="progress">
        <template #default="{ registry }">
            <Panel title="Endpoints" sub="live = real endpoint; mock = fixture" :span="12">
                <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                    <Tile label="Widgets" :value="String(registry.totals.total)" :delta="`${registry.sections.length} sections`" />
                    <Tile label="Live" :value="String(registry.totals.live)" :delta="share(registry.totals.live, registry.totals.total)" tone="up" />
                    <Tile label="Partial" :value="String(registry.totals.partial)" delta="real endpoint, some fields dummy" tone="warn" />
                    <Tile label="Mock" :value="String(registry.totals.mock)" delta="fixture only" />
                </div>
                <div class="mt-4">
                    <Meter :live="registry.totals.live" :partial="registry.totals.partial" :mock="registry.totals.mock" />
                </div>
            </Panel>

            <Panel title="By section" :span="7" flush>
                <div class="divide-y divide-slate-900/80">
                    <a
                        v-for="s in registry.sections"
                        :key="s.key"
                        :href="`/os/${s.key === 'dashboard' ? '' : s.key}`"
                        class="flex items-center gap-3 px-4 py-2.5 hover:bg-slate-800/30"
                    >
                        <span class="w-44 shrink-0 truncate text-[12.5px] text-slate-200">{{ s.title }}</span>
                        <span class="flex-1"><Meter :live="s.progress.live" :partial="s.progress.partial" :mock="s.progress.mock" /></span>
                        <span class="w-16 shrink-0 text-right font-mono text-[11px] text-slate-400"
                            >{{ s.progress.live }} / {{ s.progress.total }}</span
                        >
                    </a>
                </div>
            </Panel>

            <Panel title="By phase" sub="roadmap" :span="5" flush>
                <div class="divide-y divide-slate-900/80">
                    <div v-for="p in phases(registry)" :key="p.key" class="px-4 py-2.5">
                        <div class="mb-1.5 flex items-center gap-2 text-[12px]">
                            <span class="font-mono text-slate-600">{{ p.key }}</span>
                            <span class="text-slate-200">{{ p.name }}</span>
                            <span class="flex-1" />
                            <span class="font-mono text-[11px] text-slate-400">{{ p.live }} / {{ p.total }}</span>
                        </div>
                        <Meter :live="p.live" :partial="p.partial" :mock="p.mock" />
                    </div>
                </div>
            </Panel>

            <Panel title="All widgets" sub="click a column to sort" :span="12" flush>
                <DataTable :columns="COLUMNS" :rows="widgets(registry)" row-key="id">
                    <template #cell-status="{ value }">
                        <StatusChip :value="String(value ?? '')" />
                    </template>
                </DataTable>
            </Panel>
        </template>
    </Screen>
</template>
