<script setup lang="ts">
/** F-110 — Analytics & Agents: what runs on its own (schedule, agent loops, events), what it cost, what it found. */
import ResFeed from '../../memeos/blocks/ResFeed.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import ResTiles from '../../memeos/blocks/ResTiles.vue';
import Screen from '../../memeos/blocks/Screen.vue';
</script>

<template>
    <Screen title="Analytics & Agents" sub="Continuous analytics: every job, every run, every cap. Agents only read facts computed by code." active="analytics">
        <template #default="{ path }">
            <ResTiles title="Budgets today" sub="daily caps" :path="path('analytics.budgets')" :span="12" />
            <ResTable title="Job catalogue" :path="path('analytics.jobs')" :span="7" row-key="job" :chips="['state', 'last_status']" />
            <ResFeed title="Findings" sub="AI interpretation" :path="path('analytics.insights')" :span="5" :limit="8" />
            <ResTable title="Run log" :path="path('analytics.runs')" :span="12" row-key="started" :chips="['status']" :limit="25" />
        </template>
    </Screen>
</template>
