import { shallowRef } from 'vue';
import type { Registry } from '../types';
import { apiGet } from './api';

const registry = shallowRef<Registry | null>(null);
const failed = shallowRef<string | null>(null);
let inflight: Promise<void> | null = null;

/** Navigation + widgets + build progress, loaded once per page load from GET /api/v1/ui/registry. */
export function useRegistry() {
    if (registry.value === null && inflight === null) {
        inflight = apiGet<{ data: Registry }>('/ui/registry')
            .then((r) => {
                registry.value = r.data;
            })
            .catch((e: unknown) => {
                failed.value = e instanceof Error ? e.message : 'registry unavailable';
                inflight = null;
            });
    }
    return { registry, failed };
}

export function percentLive(p: { total: number; live: number }): number {
    return p.total === 0 ? 0 : Math.floor((p.live * 100) / p.total);
}
