// The two write actions the screens trigger. Both endpoints already exist in the app (run launch and the
// AI kill switch were made live in Sprint 01); the request shape below is the lead's best guess.
// WIRE: data/api.ts is the only place the UI talks to the server. Replace the local `post` below with the POST
// helper the existing run and kill-switch buttons already use, keep the two exported signatures, then delete
// this comment.
export interface ActionResult {
    ok: boolean;
    message: string;
}

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m && m[1] ? decodeURIComponent(m[1]) : '';
}

async function post(path: string, body: Record<string, unknown>): Promise<ActionResult> {
    try {
        const res = await fetch(`/api/v1${path}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify(body),
        });
        if (res.ok) return { ok: true, message: 'accepted' };
        if (res.status === 403) return { ok: false, message: 'your role may not do this' };
        return { ok: false, message: `request rejected (HTTP ${res.status})` };
    } catch (e) {
        return { ok: false, message: e instanceof Error ? e.message : 'request failed' };
    }
}

/** Start one paper run on the sample dataset. Never a live order: the server has no such path. */
export const startSampleRun = (): Promise<ActionResult> => post('/simulations', { preset: 'sample' });

/** Pause or resume every AI agent (the global kill switch). */
export const setAiPaused = (paused: boolean): Promise<ActionResult> => post('/ops/kill-switch', { paused });
