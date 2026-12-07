import { onScopeDispose, ref, shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue';
import type { ResourceEnvelope, ResourceMeta } from '../types';
import { ApiError, apiGet } from './api';

/**
 * Loads one UI resource. There is no client-side mock switch: dummy data comes from the same
 * endpoint with meta.source = "mock" (ADR-0009), so going live needs zero frontend changes.
 * On error the widget shows "unavailable" - never stale numbers, never zeros (spec 14.2).
 */
export function useResource<T>(path: MaybeRefOrGetter<string>) {
    const state = ref<'loading' | 'ready' | 'error' | 'forbidden'>('loading');
    const data = shallowRef<T | null>(null);
    const meta = shallowRef<ResourceMeta | null>(null);
    const error = ref<string | null>(null);
    let ctrl: AbortController | null = null;

    async function load(): Promise<void> {
        ctrl?.abort();
        ctrl = new AbortController();
        const mine = ctrl;
        state.value = 'loading';
        try {
            const res = await apiGet<ResourceEnvelope<T>>(toValue(path), mine.signal);
            if (mine.signal.aborted) return;
            data.value = res.data;
            meta.value = res.meta;
            error.value = null;
            state.value = 'ready';
        } catch (e: unknown) {
            if (mine.signal.aborted) return;
            data.value = null;
            meta.value = null;
            error.value = e instanceof Error ? e.message : 'request failed';
            // If the RBAC says 403 the widget tells the user they have no access
            // (writer task W-007: viewers and analysts see "no access", not an error).
            state.value = e instanceof ApiError && e.status === 403 ? 'forbidden' : 'error';
        }
    }

    watch(() => toValue(path), load, { immediate: true });
    onScopeDispose(() => ctrl?.abort());

    return { state, data, meta, error, reload: load };
}
