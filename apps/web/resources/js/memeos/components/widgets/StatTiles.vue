<script setup lang="ts">
import type { TilesData } from '../../types';
defineProps<{ data: TilesData }>();
</script>

<template>
    <div class="mo-tiles">
        <div v-for="t in data.tiles" :key="t.label" class="mo-tile" :class="t.state">
            <span>{{ t.label }}</span>
            <b v-if="t.value !== null">{{ t.value }}<small v-if="t.unit">{{ t.unit }}</small></b>
            <b v-else class="mo-unknown">unknown</b>
            <em v-if="t.hint">{{ t.hint }}</em>
        </div>
    </div>
</template>
