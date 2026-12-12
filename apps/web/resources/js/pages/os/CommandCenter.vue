<script setup lang="ts">
/**
 * F-102 — Command Center. Composition and order of blocks follow the prototype (rule V-1):
 * tiles → market pulse + live tape → candidate pipeline → risk alerts / agent activity / system.
 *
 * Live resources stay live (rule V-4): system.pulse, system.services, risk.alerts, analytics.insights.
 * The two new blocks (market.tape, candidates.pipeline) are mock fixtures with a MOCK badge.
 */
import { computed } from 'vue';
import OsShell from '../../memeos/layouts/OsShell.vue';
import ResTiles from '../../memeos/blocks/ResTiles.vue';
import { AreaChart, Panel, Tile } from '../../memeos/kit';
import { useRegistry } from '../../memeos/data/useRegistry';
import { useResource } from '../../memeos/data/useResource';

type Tiles = { tiles: { label: string; value: string; hint: string; state: string }[] };
type Series = { series: { name: string; points: [number, number][] }[]; x_label: string; y_label: string };
type Tape = { items: { at: string; title: string; body: string; severity: string; tag: string }[] };
type Pipeline = { bars: { label: string; note: string; value: number }[] };
type Alerts = { items: { title: string; body: string; severity: string; at: string }[] };
type Services = { columns: { key: string; label: string; align?: 'left' | 'right' }[]; rows: Record<string, unknown>[] };

const { registry } = useRegistry();

const pulse = useResource<Tiles>('/system/pulse');
const marketPulse = useResource<Series>('/market/pulse');
const tape = useResource<Tape>('/market/tape');
const pipeline = useResource<Pipeline>('/candidates/pipeline');
const alerts = useResource<Alerts>('/risk/alerts');
const insights = useResource<Alerts>('/analytics/insights');
const services = useResource<Services>('/system/services');

const pulseTiles = computed(() => pulse.data.value?.tiles ?? []);
const seriesPoints = computed(() => (marketPulse.data.value?.series?.[0]?.points ?? []).map((p) => Number(p[1])));
const tapeItems = computed(() => tape.data.value?.items ?? []);
const stages = computed(() => pipeline.data.value?.bars ?? []);
const alertItems = computed(() => alerts.data.value?.items ?? []);
const insightItems = computed(() => insights.data.value?.items ?? []);

const toneOf = (state: string): 'up' | 'dn' | 'warn' | 'mut' =>
    state === 'ok' ? 'up' : state === 'warn' ? 'warn' : state === 'bad' ? 'dn' : 'mut';

const severityDot = (s: string): string =>
    s === 'critical' ? 'bg-rose-400' : s === 'warning' ? 'bg-amber-300' : 'bg-slate-500';

function timeOf(at: string): string {
    return at.length > 10 ? at.slice(11, 19) : at;
}
</script>

<template>
    <OsShell
        title="Command Center"
        sub="What the market, the pipeline and the system are doing right now."
        active="dashboard"
        :progress="registry?.totals ?? null"
    >
        <template #actions>
            <a
                href="/os/simulation-lab"
                class="rounded-md bg-[#8b6cff] px-3 py-1.5 text-[12px] font-medium text-[#0b0f16] hover:bg-[#9d81ff]"
                >New paper run</a
            >
        </template>

        <!-- F-203: the metric tiles ARE a registry widget (system.pulse); a plain div made the browser
             gate see one panel fewer than the registry lists. The section carries the same data-source. -->
        <section
            class="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-7"
            :data-source="pulse.meta.value?.source ?? 'none'"
        >
            <Tile
                v-for="t in pulseTiles"
                :key="t.label"
                :label="t.label"
                :value="t.value"
                :delta="t.hint"
                :tone="toneOf(t.state)"
            />
            <Tile
                v-if="pulseTiles.length === 0"
                label="System"
                value="—"
                delta="pulse unavailable"
                tone="mut"
            />
        </section>

        <div class="mt-3 grid grid-cols-1 items-start gap-3 xl:grid-cols-12">
            <ResTiles
                title="Performance summary (paper)"
                sub="completed runs, last 7 days"
                path="/performance/summary"
                :span="12"
            />

            <Panel
                title="Market pulse"
                sub="events / min"
                :span="8"
                :state="marketPulse.state.value"
                :meta="marketPulse.meta.value"
                :error="marketPulse.error.value"
            >
                <AreaChart :points="seriesPoints" :height="190" color="#37c6ff" label="last 6 h" />
            </Panel>

            <Panel
                title="Live tape"
                sub="canonical events"
                :span="4"
                flush
                :state="tape.state.value"
                :meta="tape.meta.value"
                :error="tape.error.value"
                :empty="tapeItems.length === 0"
            >
                <div class="max-h-[268px] divide-y divide-slate-900/80 overflow-y-auto">
                    <div v-for="(e, i) in tapeItems" :key="i" class="flex items-start gap-2 px-4 py-1.5 text-[11.5px]">
                        <span class="font-mono text-[10.5px] text-slate-600">{{ timeOf(e.at) }}</span>
                        <span
                            class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full"
                            :class="e.severity === 'bad' ? 'bg-rose-400' : e.severity === 'warn' ? 'bg-amber-300' : 'bg-sky-400'"
                        />
                        <span class="min-w-0">
                            <b class="text-slate-200">{{ e.title }}</b>
                            <span class="block truncate text-[10.5px] text-slate-500">{{ e.body }}</span>
                        </span>
                    </div>
                </div>
            </Panel>

            <Panel
                title="Candidate pipeline"
                sub="token → score → paper simulation → decision"
                :span="12"
                :state="pipeline.state.value"
                :meta="pipeline.meta.value"
                :error="pipeline.error.value"
                :empty="stages.length === 0"
            >
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <div v-for="s in stages" :key="s.label" class="rounded-lg border border-slate-800/70 bg-[#0b0f16] p-2.5">
                        <div class="mb-2 flex items-center gap-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            {{ s.label }}<span class="text-slate-600">· {{ s.value }}</span>
                        </div>
                        <div class="text-[11px] leading-snug text-slate-400">{{ s.note }}</div>
                    </div>
                </div>
            </Panel>

            <Panel
                title="Risk alerts"
                sub=""
                :span="4"
                flush
                :state="alerts.state.value"
                :meta="alerts.meta.value"
                :error="alerts.error.value"
                :empty="alertItems.length === 0"
            >
                <div class="divide-y divide-slate-900/80">
                    <div v-for="a in alertItems.slice(0, 4)" :key="a.title" class="px-4 py-2">
                        <div class="flex items-center gap-2">
                            <span class="h-1.5 w-1.5 rounded-full" :class="severityDot(a.severity)" />
                            <b class="text-[12px] text-slate-200">{{ a.title }}</b>
                            <span class="flex-1" />
                            <span class="font-mono text-[10px] text-slate-600">{{ a.at }}</span>
                        </div>
                        <p class="mt-0.5 text-[11px] leading-snug text-slate-500">{{ a.body }}</p>
                    </div>
                </div>
            </Panel>

            <Panel
                title="Agent activity"
                sub=""
                :span="4"
                flush
                :state="insights.state.value"
                :meta="insights.meta.value"
                :error="insights.error.value"
                :empty="insightItems.length === 0"
            >
                <div class="divide-y divide-slate-900/80">
                    <div v-for="i in insightItems.slice(0, 3)" :key="i.title" class="px-4 py-2">
                        <div class="flex items-center gap-2">
                            <b class="text-[12px] text-slate-200">{{ i.title }}</b>
                            <span class="flex-1" />
                            <span class="font-mono text-[10px] text-slate-600">{{ i.at }}</span>
                        </div>
                        <p class="mt-0.5 text-[11px] leading-snug text-slate-500">{{ i.body }}</p>
                    </div>
                </div>
            </Panel>

            <Panel
                title="System"
                sub=""
                :span="4"
                flush
                :state="services.state.value"
                :meta="services.meta.value"
                :error="services.error.value"
                :empty="(services.data.value?.rows ?? []).length === 0"
            >
                <div class="divide-y divide-slate-900/80">
                    <div
                        v-for="row in services.data.value?.rows ?? []"
                        :key="String(row.service)"
                        class="flex items-center gap-2 px-4 py-1.5 text-[11.5px]"
                    >
                        <span
                            class="h-1.5 w-1.5 shrink-0 rounded-full"
                            :class="
                                row.status === 'ok'
                                    ? 'bg-emerald-400'
                                    : row.status === 'down'
                                      ? 'bg-rose-400'
                                      : 'bg-slate-600'
                            "
                        />
                        <span class="text-slate-300">{{ row.service }}</span>
                        <span class="flex-1" />
                        <span class="font-mono text-[10px] text-slate-500">{{
                            row.heartbeat && String(row.heartbeat).length > 10 ? String(row.heartbeat).slice(11, 19) : (row.heartbeat ?? '—')
                        }}</span>
                    </div>
                </div>
            </Panel>
        </div>
    </OsShell>
</template>
