<script setup lang="ts">
/** Facts (label/value pairs) bound to one registry resource. */
import { computed } from 'vue';
import { Panel } from '../kit';
import KeyValue from '../kit/KeyValue.vue';
import { useResource } from '../data/useResource';
import type { KvData } from '../types';

const props = withDefaults(defineProps<{ title: string; sub?: string; path: string; span?: number; cols?: 1 | 2 }>(), {
    sub: '',
    span: 6,
    cols: 1,
});

const { data, meta, state, error } = useResource<KvData>(props.path);
const pairs = computed(() => data.value?.pairs ?? []);
</script>

<template>
    <Panel :title="props.title" :sub="props.sub" :span="props.span" :state="state" :meta="meta" :error="error" :empty="pairs.length === 0">
        <KeyValue :pairs="pairs" :cols="props.cols" />
    </Panel>
</template>
