// The ONLY place the MEME OS UI talks to the server. The browser never calls anything but Laravel (spec 2.1).
export class ApiError extends Error {
    constructor(
        public readonly status: number,
        message: string,
    ) {
        super(message);
    }
}

export async function apiGet<T>(path: string, signal?: AbortSignal): Promise<T> {
    const res = await fetch('/api/v1' + path, {
        credentials: 'same-origin',
        signal,
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) {
        throw new ApiError(res.status, `GET ${path} -> ${res.status}`);
    }
    return (await res.json()) as T;
}

/** "/wallets/{id}/profile" + {id: "w1"} -> "/wallets/w1/profile". Missing params fall back to "demo" (overview pages show a sample entity). */
export function resolvePath(path: string, params: Record<string, string> = {}): string {
    return path.replace(/\{(\w+)\}/g, (_m, key: string) => encodeURIComponent(params[key] ?? 'demo'));
}
