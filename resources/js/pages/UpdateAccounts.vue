<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { handOver } from '@/lib/handoff';
import { dayOf } from '@/lib/money';
import { Head, Link, router } from '@inertiajs/vue3';
import { Check, ExternalLink, FileUp, Landmark, LineChart, Lock } from 'lucide-vue-next';
import { ref } from 'vue';

const props = defineProps<{
    banks: { name: string; url: string; accounts: string[]; last_file: string | null; investments: boolean }[];
    others: string[];
}>();

const opened = ref<string[]>([]);
const investing = props.banks.filter((b) => b.investments).map((b) => b.name);

function choose(e: Event) {
    const input = e.target as HTMLInputElement;
    const files = [...(input.files ?? [])];
    input.value = '';
    if (!files.length) return;
    handOver(files);
    router.visit(route('imports.index'));
}
</script>

<template>
    <Head title="Update my accounts" />
    <AppLayout :breadcrumbs="[{ title: 'Update my accounts', href: '/update' }]">
        <div class="mx-auto flex w-full max-w-xl flex-col gap-6 p-4">
            <h1 class="text-xl font-semibold">Update my accounts</h1>

            <div class="flex gap-3 rounded-2xl bg-card p-4 md:border">
                <Lock class="mt-0.5 size-5 shrink-0 text-emerald-700 dark:text-emerald-400" aria-hidden="true" />
                <p>Your banks only see you signing in. This app never asks for a bank password and stores no connection.</p>
            </div>

            <section>
                <h2 class="text-lg font-bold">1. Get the files</h2>
                <p class="mb-3 mt-1 text-muted-foreground">
                    Tap a bank. Its own website opens. Sign in as usual and download your transactions as CSV or Excel.
                </p>
                <ul v-if="banks.length" class="divide-y overflow-hidden rounded-2xl bg-card md:border">
                    <li v-for="b in banks" :key="b.name">
                        <a
                            :href="b.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="flex min-h-[3.25rem] items-center gap-3 px-3.5 py-2 active:bg-muted md:hover:bg-muted/50"
                            @click="opened.includes(b.name) || opened.push(b.name)"
                        >
                            <span
                                class="grid size-9 shrink-0 place-items-center rounded-xl"
                                :class="
                                    opened.includes(b.name)
                                        ? 'bg-emerald-600/15 text-emerald-700 dark:text-emerald-400'
                                        : 'bg-primary/15 text-primary'
                                "
                                ><component
                                    :is="opened.includes(b.name) ? Check : b.investments ? LineChart : Landmark"
                                    class="size-5"
                                    aria-hidden="true"
                            /></span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold leading-snug">{{ b.name }}</span>
                                <span class="block text-sm text-muted-foreground">{{ b.accounts.join(', ') }}</span>
                                <span class="block text-sm text-muted-foreground">{{
                                    b.last_file ? 'Last file added ' + dayOf(b.last_file) : 'No file added yet'
                                }}</span>
                            </span>
                            <ExternalLink class="size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                        </a>
                    </li>
                </ul>
                <p v-if="others.length" class="mt-2 text-sm text-muted-foreground">
                    No website link yet for {{ others.join(', ') }}. Open that bank yourself and download the file there.
                </p>
                <details class="mt-3 text-sm text-muted-foreground">
                    <summary class="cursor-pointer py-1 text-primary">Can't find the download on your iPhone?</summary>
                    <p class="mt-1">
                        Some banks leave it out of their phone pages. Open the bank in Safari, tap the button beside the address, and choose Request
                        Desktop Website. If it still isn't there, download the file on your computer.
                    </p>
                </details>
            </section>

            <section>
                <h2 class="text-lg font-bold">2. Choose the files</h2>
                <p class="mb-3 mt-1 text-muted-foreground">
                    Pick all the files you downloaded, together. On iPhone they are usually in Files, under Downloads. You check everything before
                    it's added.
                </p>
                <label
                    class="flex min-h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-2xl bg-primary px-4 font-bold text-primary-foreground focus-within:ring-2 focus-within:ring-ring focus-within:ring-offset-2"
                >
                    <FileUp class="size-5" aria-hidden="true" />Choose files
                    <input type="file" class="sr-only" multiple accept=".csv,.txt,.xls,.xlsx,text/csv" @change="choose" />
                </label>
                <p v-if="investing.length" class="mt-3 text-sm text-muted-foreground">
                    A file from {{ investing.join(' or ') }} goes in
                    <Link :href="route('investments.index', { import: 1 })" class="font-semibold text-primary">Investments</Link> instead.
                </p>
            </section>
        </div>
    </AppLayout>
</template>
