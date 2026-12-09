<script setup lang="ts">
/** F-106 — Fraud Explorer: wallet clusters and the cases built on them. Signals with confidence, not accusations. */
import ResFeed from '../../memeos/blocks/ResFeed.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';
</script>

<template>
    <Screen title="Fraud Explorer" sub="Clusters and cases. Every item is a signal with a confidence, never a verdict." active="fraud">
        <template #default="{ path }">
            <ResTable title="Clusters" :path="path('fraud.clusters')" :span="7" row-key="cluster_id" />
            <ResFeed title="Cases" sub="with the alternative hypothesis" :path="path('fraud.cases')" :span="5" />
        </template>
    </Screen>
</template>
