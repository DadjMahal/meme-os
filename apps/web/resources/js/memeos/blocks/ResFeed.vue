<script setup lang="ts">
/** A feed (alerts, AI findings, checklist) bound to one registry resource. */
import { computed } from 'vue';
import { Panel } from '../kit';
import Feed from '../kit/Feed.vue';
import { useResource } from '../data/useResource';
import type { ListData } from '../types';

const props = withDefaults(defineProps<{ title: string; sub?: string; path: string; span?: number; limit?: number }>(), {
    sub: '',
    span: 6,
    limit: 0,
});

const { data, meta, state, error } = useResource<ListData>(props.path);
const items = computed(() => data.value?.items ?? []);
</script>

<template>
    <Panel :title="props.title" :sub="props.sub" :span="props.span" flush :state="state" :meta="meta" :error="error" :empty="items.length === 0">
        <Feed :items="items" :limit="props.limit" />
    </Panel>
</template>
