// The two write actions the screens trigger. Both endpoints already exist in the app (run launch and the
// AI kill switch were made live in Sprint 01). The network call goes through data/api.ts like every other call.
import { ApiError, apiPost } from './api';

export interface ActionResult {
    ok: boolean;
    message: string;
    /** The id the server returned when the action created something (a run, a version, ...). */
    runId?: string;
}

/** Start one paper run on the sample dataset. Never a live order: the server has no such path. */
export async function startSampleRun(): Promise<ActionResult> {
    try {
        const body = await apiPost<{ data?: { id?: string } }>('/simulations/sample');
        return { ok: true, message: `queued run ${body.data?.id?.slice(0, 8) ?? ''}`.trim(), runId: body.data?.id };
    } catch (e) {
        if (e instanceof ApiError && e.status === 403) return { ok: false, message: 'your role may not do this' };
        return { ok: false, message: e instanceof Error ? e.message : 'request failed' };
    }
}

/** Pause or resume every AI agent (the global kill switch) — exactly what AiPauseSwitch sends. */
export async function setAiPaused(paused: boolean): Promise<ActionResult> {
    try {
        await apiPost('/ops/ai-pause', { paused });
        return { ok: true, message: paused ? 'agents paused' : 'agents resumed' };
    } catch (e) {
        if (e instanceof ApiError && e.status === 403) return { ok: false, message: 'your role may not do this' };
        return { ok: false, message: e instanceof Error ? e.message : 'request failed' };
    }
}
