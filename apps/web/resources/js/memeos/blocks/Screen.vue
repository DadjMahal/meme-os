<script setup lang="ts">
/**
 * Page frame shared by every /os screen: shell, registry, 12-column grid.
 * The default slot receives `path(resource, id?)`, which resolves a registry resource to the URL the
 * server announced for it, and the registry itself.
 */
import OsShell from '../layouts/OsShell.vue';
import { resourcePath } from '../data/paths';
import { useRegistry } from '../data/useRegistry';

const props = withDefaults(defineProps<{ title: string; sub?: string; active: string }>(), { sub: '' });

const { registry } = useRegistry();
const path = (resource: string, id?: string): string => resourcePath(registry.value, resource, id);
</script>

<template>
    <OsShell :title="props.title" :sub="props.sub" :active="props.active" :progress="registry?.totals ?? null">
        <template #actions><slot name="actions" /></template>
        <div v-if="registry" class="grid grid-cols-1 items-start gap-3 xl:grid-cols-12">
            <slot :path="path" :registry="registry" />
        </div>
        <p v-else class="text-[12px] text-slate-500">Loading the registry…</p>
    </OsShell>
</template>
