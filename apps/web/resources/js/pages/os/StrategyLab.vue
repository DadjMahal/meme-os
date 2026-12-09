<script setup lang="ts">
/** F-109 — Strategy Lab: strategies by stage and the experiments that move them between stages. */
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';
</script>

<template>
    <Screen title="Strategy Lab" sub="A strategy moves research → replay → paper only through a gate. There is no live stage." active="strategy-lab">
        <template #default="{ path }">
            <ResTable title="Strategies" :path="path('strategies.list')" :span="5" row-key="strategy" :chips="['stage']" />
            <ResTable title="Experiments" :path="path('strategies.experiments')" :span="7" row-key="experiment" :chips="['stage', 'gate']" />
        </template>
    </Screen>
</template>
