<script setup lang="ts">
/**
 * F-115 — command palette (Ctrl/⌘ K): screens, tokens and wallets, arrow keys, Enter, Esc.
 *
 * Screens come from the UI registry (so a new section appears without touching this file); tokens and
 * wallets come from the same resources the screens use. Nothing here invents data: a route is opened,
 * never a write.
 */
import { computed, nextTick, onMounted, onScopeDispose, ref, watch } from 'vue';
import { useRegistry } from '../data/useRegistry';
import { useResource } from '../data/useResource';

type Entry = { id: string; label: string; hint: string; group: string; url: string };

const { registry } = useRegistry();
const tokens = useResource<{ rows: Record<string, string>[] }>('/market/tokens');
const wallets = useResource<{ rows: Record<string, string>[] }>('/wallets');

const open = ref(false);
const query = ref('');
const cursor = ref(0);
const input = ref<HTMLInputElement | null>(null);

const screens = computed<Entry[]>(() => {
    const fromRegistry = (registry.value?.sections ?? []).map((s) => ({
        id: `screen:${s.key}`,
        label: s.title,
        hint: `${s.widgets.length} widgets`,
        group: 'Screens',
        url: s.key === 'dashboard' ? '/os' : `/os/${s.key}`,
    }));
    return [
        ...fromRegistry,
        { id: 'screen:kit', label: 'Component kit', hint: 'kit', group: 'Screens', url: '/os/kit' },
        { id: 'screen:progress', label: 'Scope & Progress', hint: 'progress', group: 'Screens', url: '/os/progress' },
    ];
});

const tokenEntries = computed<Entry[]>(() =>
    (tokens.data.value?.rows ?? []).slice(0, 20).map((r) => ({
        id: `token:${r.token_id}`,
        label: r.symbol ?? r.token_id,
        hint: r.token_id ?? '',
        group: 'Tokens',
        url: `/os/tokens/${encodeURIComponent(String(r.token_id ?? 'demo-1').replace(/^token:/, ''))}`,
    })),
);

const walletEntries = computed<Entry[]>(() =>
    (wallets.data.value?.rows ?? []).slice(0, 20).map((r) => ({
        id: `wallet:${r.wallet_id}`,
        label: r.wallet_id ?? 'wallet',
        hint: `${r.style ?? ''} · ${r.pnl_30d_sol ?? ''} SOL`,
        group: 'Wallets',
        url: `/os/wallets/${encodeURIComponent(String(r.wallet_id ?? 'demo-1').replace(/^wallet:/, ''))}`,
    })),
);

const results = computed<Entry[]>(() => {
    const q = query.value.trim().toLowerCase();
    const all = [...screens.value, ...tokenEntries.value, ...walletEntries.value];
    const pool = q === '' ? screens.value : all;
    return pool
        .filter((e) => q === '' || `${e.label} ${e.hint} ${e.group}`.toLowerCase().includes(q))
        .slice(0, 12);
});

watch(results, () => {
    cursor.value = 0;
});

function show(): void {
    open.value = true;
    query.value = '';
    cursor.value = 0;
    void nextTick(() => input.value?.focus());
}

function hide(): void {
    open.value = false;
}

function go(entry: Entry | undefined): void {
    if (!entry) return;
    hide();
    window.location.assign(entry.url);
}

function onKey(e: KeyboardEvent): void {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        open.value ? hide() : show();
        return;
    }
    if (!open.value) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        hide();
    } else if (e.key === 'ArrowDown') {
        e.preventDefault();
        cursor.value = Math.min(results.value.length - 1, cursor.value + 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        cursor.value = Math.max(0, cursor.value - 1);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        go(results.value[cursor.value]);
    }
}

onMounted(() => window.addEventListener('keydown', onKey));
onScopeDispose(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <div v-if="open" class="fixed inset-0 z-50 flex items-start justify-center bg-black/60 pt-[12vh]" @click.self="hide">
        <div class="w-[560px] max-w-[92vw] overflow-hidden rounded-xl border border-slate-700/70 bg-[#0e131c] shadow-2xl">
            <input
                ref="input"
                v-model="query"
                data-palette-input
                placeholder="Jump to a screen, token or wallet…"
                class="w-full border-b border-slate-800 bg-transparent px-4 py-3 text-[13px] text-slate-100 placeholder:text-slate-600 focus:outline-none"
            />
            <ul class="max-h-[52vh] overflow-y-auto py-1">
                <li v-if="results.length === 0" class="px-4 py-3 text-[12px] text-slate-500">Nothing matched.</li>
                <li
                    v-for="(r, i) in results"
                    :key="r.id"
                    data-palette-item
                    class="flex cursor-pointer items-center gap-2 px-4 py-2 text-[12.5px]"
                    :class="i === cursor ? 'bg-slate-800/70 text-slate-100' : 'text-slate-400'"
                    @mouseenter="cursor = i"
                    @click="go(r)"
                >
                    <span class="w-[62px] shrink-0 text-[9.5px] uppercase tracking-wider text-slate-600">{{ r.group }}</span>
                    <span class="truncate">{{ r.label }}</span>
                    <span class="flex-1" />
                    <span class="truncate font-mono text-[10.5px] text-slate-600">{{ r.hint }}</span>
                </li>
            </ul>
            <div class="border-t border-slate-800 px-4 py-1.5 text-[10.5px] text-slate-600">
                ↑↓ move · Enter open · Esc close · Ctrl K
            </div>
        </div>
    </div>
</template>
