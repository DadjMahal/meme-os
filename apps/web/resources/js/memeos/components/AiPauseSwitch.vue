<script setup lang="ts">
// Task W-008: the AI pause switch for the Operations screen (operator and up).
// It is fail-closed on the server: an unreadable flag is reported as paused.
import type { SharedData } from '../../types';
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const page = usePage<SharedData>();
const role = computed(() => (page.props.auth?.user as { role?: string } | undefined)?.role ?? 'viewer');
const allowed = computed(() => ['operator', 'administrator'].includes(role.value));

const paused = ref<boolean | null>(null);
const busy = ref(false);
const note = ref<string | null>(null);

async function refresh(): Promise<void> {
    const res = await fetch('/api/v1/ops/kill-switch', { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) {
        note.value = res.status === 403 ? 'немає доступу' : `read failed (${res.status})`;
        return;
    }
    const body = (await res.json()) as { data?: { pairs?: { k: string; v: string | null }[] } };
    const pair = body.data?.pairs?.find((p) => p.k === 'AI agents');
    paused.value = pair?.v === 'paused';
}

async function toggle(): Promise<void> {
    busy.value = true;
    note.value = null;
    try {
        const res = await fetch('/api/v1/ops/ai-pause', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
            },
            body: JSON.stringify({ paused: !paused.value }),
        });
        if (!res.ok) {
            note.value = res.status === 403 ? 'немає доступу' : `request failed (${res.status})`;
            return;
        }
        const body = (await res.json()) as { data?: { ai_paused?: boolean } };
        paused.value = Boolean(body.data?.ai_paused);
        note.value = 'audited';
        window.dispatchEvent(new CustomEvent('memeos:flags-changed'));
    } finally {
        busy.value = false;
    }
}

void refresh();
</script>

<template>
    <div v-if="allowed" class="mo-actions">
        <button type="button" class="mo-btn" :disabled="busy" @click="toggle">
            {{ paused === null ? 'AI pause: unknown' : paused ? 'Resume AI agents' : 'Pause AI agents' }}
        </button>
        <span v-if="note" class="mo-action-note">{{ note }}</span>
    </div>
</template>
