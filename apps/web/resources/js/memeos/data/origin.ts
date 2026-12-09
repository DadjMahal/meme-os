/**
 * W-032 (ADR-0016): the shell must be able to say "part of what you see is generated" without every screen
 * repeating the rule. Panels report the origin the server sent; the shell shows a banner while any panel on
 * the current page is synthetic. The counter resets on navigation because each page mounts its own panels.
 */
import { computed, ref } from 'vue';

const synthetic = ref(0);

export function useOrigin() {
    return {
        anySynthetic: computed(() => synthetic.value > 0),
        count: computed(() => synthetic.value),
        note(origin: string | undefined): void {
            if (origin === 'synthetic' || origin === 'mixed') synthetic.value += 1;
        },
        forget(origin: string | undefined): void {
            if ((origin === 'synthetic' || origin === 'mixed') && synthetic.value > 0) synthetic.value -= 1;
        },
        reset(): void {
            synthetic.value = 0;
        },
    };
}
