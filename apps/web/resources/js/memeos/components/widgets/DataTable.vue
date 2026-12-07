<script setup lang="ts">
import type { TableData } from '../../types';
defineProps<{ data: TableData }>();
</script>

<template>
    <table class="mo-table">
        <thead>
            <tr>
                <th v-for="c in data.columns" :key="c.key" :class="{ r: c.align === 'right' }">{{ c.label }}</th>
            </tr>
        </thead>
        <tbody>
            <tr v-for="(row, i) in data.rows" :key="i">
                <td v-for="c in data.columns" :key="c.key" :class="{ r: c.align === 'right' }">
                    <span v-if="row[c.key] === null" class="mo-unknown">unknown</span>
                    <template v-else>{{ row[c.key] }}</template>
                </td>
            </tr>
        </tbody>
    </table>
</template>
