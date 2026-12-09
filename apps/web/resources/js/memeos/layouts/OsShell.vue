<script setup lang="ts">
/**
 * F-100 — the shell: five sidebar groups with live/mock counters from the registry, a sticky header with
 * state chips from the server, and the screen title block. Structure follows the prototype
 * (design/prototype/index.html); nothing here is invented per screen.
 *
 * The AI chip is not decoration: it reads ops.kill_switch, so pausing AI changes the chip without a reload.
 */
import { computed, onMounted, ref } from 'vue';
import { useResource } from '../data/useResource';
import { useRegistry } from '../data/useRegistry';
import { useOrigin } from '../data/origin';
import CommandPalette from '../components/CommandPalette.vue';
import type { Progress } from '../types';

const props = withDefaults(defineProps<{ title: string; sub?: string; active?: string; progress?: Progress | null }>(), {
    sub: '',
    active: '',
    progress: null,
});

const { registry } = useRegistry();
const { anySynthetic, count: syntheticCount } = useOrigin();
const kill = useResource<{ paused: boolean; paused_at?: string | null }>('/ops/kill-switch');

const groups = computed(() => {
    const sections = registry.value?.sections ?? [];
    const byKey = (keys: string[]) =>
        keys.map((k) => sections.find((s) => s.key === k)).filter((s): s is NonNullable<typeof s> => Boolean(s));

    return [
        { label: 'Watch', items: byKey(['dashboard', 'market-radar', 'tokens']) },
        { label: 'Intelligence', items: byKey(['wallets', 'fraud']) },
        { label: 'Labs', items: byKey(['simulation-lab', 'budget-lab', 'strategy-lab']) },
        { label: 'Agents', items: byKey(['analytics', 'ai-control']) },
        { label: 'System', items: byKey(['project-studio', 'operations']) },
    ].filter((g) => g.items.length > 0);
});

const paused = computed(() => Boolean(kill.data.value?.paused));
const liveCount = computed(() => props.progress?.live ?? 0);
const mockCount = computed(() => props.progress?.mock ?? 0);
const clock = ref(new Date().toISOString().slice(11, 19));

let timer: ReturnType<typeof setInterval> | null = null;
onMounted(() => {
    timer = setInterval(() => {
        clock.value = new Date().toISOString().slice(11, 19);
    }, 1000);
});
import { onScopeDispose } from 'vue';
onScopeDispose(() => {
    if (timer !== null) clearInterval(timer);
});
</script>

<template>
    <div class="flex min-h-screen bg-[#070a0f] text-slate-200">
        <CommandPalette />
        <aside class="sticky top-0 hidden h-screen w-[228px] shrink-0 flex-col border-r border-slate-800/70 bg-[#090d13] lg:flex">
            <div class="flex items-center gap-2 border-b border-slate-800/70 px-4 py-3.5">
                <span class="grid h-7 w-7 place-items-center rounded-md bg-[#8b6cff] text-[13px] font-bold text-[#0b0f16]">M</span>
                <div>
                    <div class="text-[13px] font-semibold leading-none">MEME OS</div>
                    <div class="mt-1 text-[10px] uppercase tracking-widest text-slate-500">control plane</div>
                </div>
            </div>

            <nav class="flex-1 overflow-y-auto px-2 py-3">
                <div v-for="g in groups" :key="g.label" class="mb-4">
                    <div class="px-2 pb-1.5 text-[9.5px] font-semibold uppercase tracking-[0.14em] text-slate-600">
                        {{ g.label }}
                    </div>
                    <a
                        v-for="s in g.items"
                        :key="s.key"
                        :href="`/os/${s.key === 'dashboard' ? '' : s.key}`"
                        class="mb-0.5 flex items-center gap-2 rounded-md px-2 py-[7px] text-[12.5px] text-slate-400 hover:bg-slate-800/40 hover:text-slate-100"
                        :class="props.active === s.key ? 'bg-slate-800/60 text-slate-100' : ''"
                    >
                        <span class="h-1.5 w-1.5 rounded-full" :class="props.active === s.key ? 'bg-[#8b6cff]' : 'bg-slate-700'" />
                        <span class="flex-1 truncate">{{ s.title }}</span>
                        <span class="font-mono text-[9.5px] text-slate-600">{{ s.widgets.length }}</span>
                    </a>
                </div>
            </nav>

            <div class="border-t border-slate-800/70 px-4 py-3 text-[10.5px] text-slate-500">
                <div class="flex items-center justify-between">
                    <span>live</span><span class="font-mono text-emerald-400">{{ liveCount }}</span>
                </div>
                <div class="mt-1 flex items-center justify-between">
                    <span>mock</span><span class="font-mono text-slate-400">{{ mockCount }}</span>
                </div>
                <a href="/os/progress" class="mt-2 block text-[10.5px] text-[#8b6cff] hover:underline">scope &amp; progress →</a>
            </div>
        </aside>

        <div class="min-w-0 flex-1">
            <header class="sticky top-0 z-20 flex flex-wrap items-center gap-2 border-b border-slate-800/70 bg-[#070a0f]/95 px-5 py-2.5 backdrop-blur">
                <span class="flex items-center gap-1.5 rounded-full border border-emerald-400/25 bg-emerald-400/10 px-2 py-[2px] text-[10.5px] text-emerald-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-400" /> paper
                </span>
                <span
                    class="flex items-center gap-1.5 rounded-full border px-2 py-[2px] text-[10.5px]"
                    :class="paused ? 'border-rose-400/30 bg-rose-400/10 text-rose-300' : 'border-sky-400/25 bg-sky-400/10 text-sky-300'"
                >
                    <span class="h-1.5 w-1.5 rounded-full" :class="paused ? 'bg-rose-400' : 'bg-sky-400'" />
                    AI {{ paused ? 'paused' : 'active' }}
                </span>
                <span class="flex items-center gap-1.5 rounded-full border border-slate-700/60 bg-slate-800/40 px-2 py-[2px] text-[10.5px] text-slate-400">
                    live {{ liveCount }} / {{ liveCount + mockCount }} resources
                </span>
                <span class="flex-1" />
                <span class="font-mono text-[10.5px] text-slate-500">{{ clock }} UTC</span>
            </header>

            <div
                v-if="anySynthetic"
                data-synthetic-banner
                class="flex items-center gap-2 border-b border-fuchsia-400/25 bg-fuchsia-400/10 px-5 py-2 text-[11.5px] text-fuchsia-200"
            >
                <span class="rounded bg-fuchsia-400/20 px-1.5 py-[1px] text-[9.5px] font-semibold tracking-widest">SYNTHETIC</span>
                {{ syntheticCount }} panel(s) on this screen show generated market data, not observed on-chain values
                (ADR-0016). Numbers are for interface work only.
            </div>

            <main class="px-5 pb-14 pt-5">
                <div class="mb-4 flex flex-wrap items-end gap-3">
                    <div>
                        <h1 class="text-[19px] font-semibold leading-tight text-slate-100">{{ props.title }}</h1>
                        <p v-if="props.sub" class="mt-1 max-w-3xl text-[12px] text-slate-500">{{ props.sub }}</p>
                    </div>
                    <span class="flex-1" />
                    <slot name="actions" />
                </div>
                <slot />
            </main>
        </div>
    </div>
</template>
