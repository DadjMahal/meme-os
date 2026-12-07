<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import '../memeos.css';
import { percentLive, useRegistry } from '../data/useRegistry';

defineProps<{ title: string; active: string }>();
const { registry, failed } = useRegistry();
const href = (key: string) => (key === 'dashboard' ? '/os' : `/os/${key}`);
</script>

<template>
    <div class="mo-app">
        <aside class="mo-side">
            <div class="mo-brand">MEME OS<small>research &amp; simulation</small></div>
            <nav v-if="registry" class="mo-nav">
                <Link v-for="s in registry.sections" :key="s.key" :href="href(s.key)" :class="{ active: active === s.key }">
                    {{ s.title }}
                    <span class="mo-pct" :class="{ done: s.progress.live === s.progress.total }">{{ s.progress.live }}/{{ s.progress.total }} live</span>
                </Link>
                <Link href="/os/progress" :class="{ active: active === 'progress' }">
                    Build progress <span class="mo-pct">{{ percentLive(registry.totals) }}%</span>
                </Link>
            </nav>
            <p v-else-if="failed" class="mo-state error">navigation unavailable — {{ failed }}</p>
        </aside>
        <div class="mo-main">
            <header class="mo-top">
                <h1>{{ title }}</h1>
                <template v-if="registry">
                    <span class="mo-bar" :title="`${registry.totals.live} live / ${registry.totals.partial} partial / ${registry.totals.mock} mock`">
                        <i class="live" :style="{ width: (registry.totals.live * 100) / registry.totals.total + '%' }" />
                        <i class="partial" :style="{ width: (registry.totals.partial * 100) / registry.totals.total + '%' }" />
                        <i class="mock" :style="{ width: (registry.totals.mock * 100) / registry.totals.total + '%' }" />
                    </span>
                    <span class="mo-badge paper">PAPER</span>
                    <!-- Rendered from the server flag; there is no UI control that can turn it on (ADR-0008). -->
                    <span class="mo-badge off">LIVE EXECUTION {{ registry.live_execution_enabled ? 'ON' : 'OFF' }}</span>
                </template>
            </header>
            <slot />
        </div>
    </div>
</template>
