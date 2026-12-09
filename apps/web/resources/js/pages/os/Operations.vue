<script setup lang="ts">
/** F-113 — Operations & Security: the append-only audit log and the kill switch. */
import { ref } from 'vue';
import KillSwitch from '../../memeos/blocks/KillSwitch.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';

const reload = ref(0);
</script>

<template>
    <Screen title="Operations & Security" sub="Who did what, and the one switch that stops the machines. Live execution does not exist in code." active="operations">
        <template #default="{ path }">
            <ResTable :key="`audit-${reload}`" title="Audit log" sub="append-only" :path="path('ops.audit_log')" :span="7" row-key="at" :limit="30" />
            <KillSwitch :key="`kill-${reload}`" :path="path('ops.kill_switch')" :span="5" @changed="reload += 1" />
        </template>
    </Screen>
</template>
