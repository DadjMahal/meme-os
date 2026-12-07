<script setup lang="ts">
// Task S-001: "Run sample replay" above the Simulation Lab table.
// The button is only rendered for roles that may create a run; the server enforces the same rule (403).
import type { SharedData } from '../../types';
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const page = usePage<SharedData>();
const role = computed(() => (page.props.auth?.user as { role?: string } | undefined)?.role ?? 'viewer');
const allowed = computed(() => ['analyst', 'strategy_editor', 'operator', 'administrator'].includes(role.value));

const running = ref(false);
const message = ref<string | null>(null);
const failed = ref(false);

async function runSample(): Promise<void> {
    running.value = true;
    message.value = null;
    failed.value = false;
    try {
        const res = await fetch('/api/v1/simulations/sample', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') },
        });
        if (!res.ok) {
            failed.value = true;
            message.value = res.status === 403 ? 'немає доступу — analyst role required' : `request failed (${res.status})`;
            return;
        }
        const body = (await res.json()) as { data?: { id?: string } };
        message.value = `queued run ${body.data?.id?.slice(0, 8) ?? ''} — the table refreshes itself`;
        window.dispatchEvent(new CustomEvent('memeos:run-started'));
    } catch (e) {
        failed.value = true;
        message.value = e instanceof Error ? e.message : 'request failed';
    } finally {
        running.value = false;
    }
}
</script>

<template>
    <div v-if="allowed" class="mo-actions">
        <button type="button" class="mo-btn primary" :disabled="running" @click="runSample">
            {{ running ? 'starting…' : 'Run sample replay' }}
        </button>
        <span v-if="message" class="mo-action-note" :class="{ error: failed }">{{ message }}</span>
    </div>
</template>
