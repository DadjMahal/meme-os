<script setup lang="ts">
import type { ListData } from '../../types';
defineProps<{ data: ListData }>();
</script>

<template>
    <ul class="mo-list">
        <li v-for="(it, i) in data.items" :key="i" :class="it.severity">
            <strong>{{ it.title }}</strong>
            <p v-if="it.body">{{ it.body }}</p>
            <small>
                <template v-if="it.tag">{{ it.tag }}</template>
                <template v-if="it.tag && it.at"> · </template>
                <template v-if="it.at">{{ it.at }}</template>
            </small>
        </li>
    </ul>
</template>
