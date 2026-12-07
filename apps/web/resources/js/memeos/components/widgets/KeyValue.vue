<script setup lang="ts">
import type { KvData } from '../../types';
defineProps<{ data: KvData }>();
</script>

<template>
    <dl class="mo-kv">
        <template v-for="p in data.pairs" :key="p.k">
            <dt>{{ p.k }}</dt>
            <dd v-if="p.v !== null">{{ p.v }}</dd>
            <dd v-else class="mo-unknown">unknown</dd>
        </template>
    </dl>
</template>
