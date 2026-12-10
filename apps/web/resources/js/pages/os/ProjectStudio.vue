<script setup lang="ts">
/**
 * F-112 — Project Studio: our own launches, how ready each one is, and the checklist that blocks a launch.
 *
 * The checklist is per project, so clicking a row switches which project it belongs to. Until a row is clicked the
 * checklist asks for the first project's key once the table has loaded — an empty panel with a LIVE badge would be
 * a worse answer than the actual first project.
 */
import { ref } from 'vue';
import ResFeed from '../../memeos/blocks/ResFeed.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';
import { useResource } from '../../memeos/data/useResource';
import type { TableData } from '../../memeos/types';

const props = withDefaults(defineProps<{ project?: string | null }>(), { project: null });

/** `project:moon-cat` in the table is `/projects/moon-cat/launch-checklist` in the API. */
const keyOf = (row: Record<string, unknown>): string => String(row.project ?? '').replace(/^project:/, '');

const selected = ref<string>(props.project ?? '');
const { data } = useResource<TableData>('/projects');

function pick(row: Record<string, unknown>): void {
    const key = keyOf(row);
    if (key !== '') selected.value = key;
}

const first = (): string => {
    const row = data.value?.rows?.[0];
    return row === undefined ? '' : keyOf(row);
};
</script>

<template>
    <Screen title="Project Studio" sub="Projects from research to launch readiness. Nothing here deploys a token." active="project-studio">
        <template #default="{ path }">
            <ResTable
                title="Projects"
                :path="path('projects.list')"
                :span="7"
                clickable
                row-key="project"
                :pills="['readiness']"
                :chips="['stage']"
                @row="pick"
            />
            <ResFeed
                :key="selected || first()"
                title="Launch checklist"
                :sub="selected || first() || 'no project selected'"
                :path="path('projects.launch_checklist', selected || first() || undefined)"
                :span="5"
            />
        </template>
    </Screen>
</template>
