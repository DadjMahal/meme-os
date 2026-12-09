<script setup lang="ts">
/** F-108 — Budget Lab: what each budget step really earns after costs, and where a budget is not executable at all. */
import ResBars from '../../memeos/blocks/ResBars.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';
</script>

<template>
    <Screen title="Budget Lab" sub="From $1 upward: net result after fees, slippage and latency. Not executable is shown, not hidden." active="budget-lab">
        <template #default="{ path }">
            <ResTable title="Budget ladder" :path="path('budget.ladder')" :span="7" row-key="budget_usd" :chips="['executable']" />
            <ResBars title="Net return by budget" sub="n/a = not executable" :path="path('budget.return_chart')" :span="5" mode="v" />
            <ResTable title="Cost breakdown" sub="per trade" :path="path('budget.cost_breakdown')" :span="12" row-key="cost" />
        </template>
    </Screen>
</template>
