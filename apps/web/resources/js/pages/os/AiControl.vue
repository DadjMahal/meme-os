<script setup lang="ts">
/** F-111 — AI Control Center: which model serves which task and what it costs. The switch that stops all of it is one click away. */
import ResTable from '../../memeos/blocks/ResTable.vue';
import ResTiles from '../../memeos/blocks/ResTiles.vue';
import Screen from '../../memeos/blocks/Screen.vue';
</script>

<template>
    <Screen title="AI Control Center" sub="Providers, routing and usage. Sensitive tasks never leave the allowed providers." active="ai-control">
        <template #actions>
            <a
                href="/os/operations"
                class="rounded-md border border-rose-400/40 px-3 py-1.5 text-[12px] font-medium text-rose-300 hover:border-rose-300"
                >Kill switch →</a
            >
        </template>
        <template #default="{ path }">
            <ResTiles title="Usage" sub="today" :path="path('ai.usage')" :span="12" />
            <ResTable title="Models" :path="path('ai.models')" :span="6" row-key="model" :chips="['health']" />
            <ResTable title="Task routing" :path="path('ai.task_routes')" :span="6" row-key="task_key" />
        </template>
    </Screen>
</template>
