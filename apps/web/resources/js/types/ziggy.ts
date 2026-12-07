import type { Page } from '@inertiajs/core';
import { Config, RouteParams } from 'ziggy-js';
import type { SharedData } from './index';

declare global {
    function route(): Config;
    function route(name: string, params?: RouteParams<typeof name> | undefined, absolute?: boolean): string;
}

declare module '@vue/runtime-core' {
    interface ComponentCustomProperties {
        route: typeof route;
        $page: Page<SharedData>;
    }
}
