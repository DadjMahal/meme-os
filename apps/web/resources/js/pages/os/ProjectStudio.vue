<script setup lang="ts">
/** F-112 — Project Studio: our own launches, how ready each one is, and the checklist that blocks a launch. */
import ResFeed from '../../memeos/blocks/ResFeed.vue';
import ResTable from '../../memeos/blocks/ResTable.vue';
import Screen from '../../memeos/blocks/Screen.vue';
</script>

<template>
    <Screen title="Project Studio" sub="Projects from research to launch readiness. Nothing here deploys a token." active="project-studio">
        <template #default="{ path }">
            <ResTable title="Projects" :path="path('projects.list')" :span="7" row-key="project" :pills="['readiness']" :chips="['stage']" />
            <ResFeed title="Launch checklist" :path="path('projects.launch_checklist')" :span="5" />
        </template>
    </Screen>
</template>
