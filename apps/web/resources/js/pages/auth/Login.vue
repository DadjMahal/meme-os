<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';

/*
 | Sprint 04 — F-200 (ADR-0029). The first screen the owner sees is part of the product: what MEME OS
 | is, and — in the local demo only — one button per role. The buttons are rendered from the server
 | prop, so with the flag off this page is a plain email/password form.
 */
type DemoRole = { role: string; label: string; sees: string };

const props = defineProps<{
    canResetPassword: boolean;
    status?: string;
    demoRoles: DemoRole[];
}>();

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const submittingRole = ref<string | null>(null);

const enterAs = (role: string) => {
    submittingRole.value = role;
    router.post(route('demo-login'), { role }, { onFinish: () => (submittingRole.value = null) });
};

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Sign in" />

    <div class="flex min-h-screen items-center justify-center bg-[#070a0f] px-4 py-10 text-slate-200">
        <div class="w-full max-w-[880px]">
            <header class="mb-6 flex items-center gap-3">
                <span class="grid h-9 w-9 place-items-center rounded-md bg-[#8b6cff] text-[15px] font-bold text-[#0b0f16]">M</span>
                <div>
                    <div class="text-[15px] font-semibold leading-none">MEME OS</div>
                    <div class="mt-1 text-[10px] uppercase tracking-widest text-slate-500">paper-trading control plane</div>
                </div>
            </header>

            <div class="grid gap-6 rounded-xl border border-slate-800/70 bg-[#090d13] p-6 md:grid-cols-[1fr_320px]">
                <section>
                    <h1 class="text-[19px] font-semibold text-slate-100">Paper trading for the Solana meme market</h1>
                    <p class="mt-2 text-[13px] leading-relaxed text-slate-400">
                        Market data, detectors and agents in one place. No real money, no wallet keys — every run is paper.
                    </p>

                    <div v-if="props.demoRoles.length" class="mt-5">
                        <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-slate-500">Local demo — one click</div>
                        <div class="mt-2 grid gap-2">
                            <button
                                v-for="r in props.demoRoles"
                                :key="r.role"
                                type="button"
                                class="flex items-center justify-between rounded-md border border-slate-800 bg-slate-900/40 px-3 py-2 text-left hover:border-[#8b6cff]/60 hover:bg-slate-800/40 disabled:opacity-60"
                                :disabled="submittingRole !== null"
                                :data-demo-role="r.role"
                                @click="enterAs(r.role)"
                            >
                                <span class="text-[13px] font-medium text-slate-100">
                                    {{ submittingRole === r.role ? 'Entering…' : `Enter as ${r.label}` }}
                                </span>
                                <span class="text-[11px] text-slate-500">{{ r.sees }}</span>
                            </button>
                        </div>
                        <p class="mt-2 text-[11px] text-slate-600">
                            Demo accounts exist only in this local environment. Every demo sign-in is written to the audit trail.
                        </p>
                    </div>

                    <p v-if="props.status" class="mt-4 text-[12px] font-medium text-emerald-400">{{ props.status }}</p>
                </section>

                <section class="border-t border-slate-800/70 pt-5 md:border-l md:border-t-0 md:pl-6 md:pt-0">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-500">Sign in with email</div>
                    <form class="mt-3 flex flex-col gap-3" @submit.prevent="submit">
                        <label class="grid gap-1 text-[12px] text-slate-400">
                            Email
                            <input
                                v-model="form.email"
                                type="email"
                                required
                                autocomplete="email"
                                placeholder="analyst@memeos.local"
                                class="rounded-md border border-slate-800 bg-[#070a0f] px-3 py-2 text-[13px] text-slate-100 outline-none focus:border-[#8b6cff]"
                            />
                            <InputError :message="form.errors.email" />
                        </label>
                        <label class="grid gap-1 text-[12px] text-slate-400">
                            Password
                            <input
                                v-model="form.password"
                                type="password"
                                required
                                autocomplete="current-password"
                                class="rounded-md border border-slate-800 bg-[#070a0f] px-3 py-2 text-[13px] text-slate-100 outline-none focus:border-[#8b6cff]"
                            />
                            <InputError :message="form.errors.password" />
                        </label>
                        <label class="flex items-center gap-2 text-[12px] text-slate-400">
                            <input v-model="form.remember" type="checkbox" class="rounded border-slate-700 bg-[#070a0f]" />
                            Keep me signed in
                        </label>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="rounded-md bg-[#8b6cff] px-3 py-2 text-[13px] font-semibold text-[#0b0f16] disabled:opacity-60"
                        >
                            Sign in
                        </button>
                    </form>
                </section>
            </div>

            <p class="mt-4 text-[11px] text-slate-600">
                Paper only (ADR-0008). No exchange keys, no private keys, no real orders.
            </p>
        </div>
    </div>
</template>
