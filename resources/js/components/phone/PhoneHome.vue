<script setup lang="ts">
import { accountIcon, categoryIcon } from '@/lib/categoryIcons';
import { dayLabel, dayOf, money } from '@/lib/money';
import { Link } from '@inertiajs/vue3';
import { ChevronRight, RefreshCw } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{
    accounts: { id: number; name: string; type_label: string; balance: number }[];
    investments: { id: number; name: string; kind_label: string; value: number | null }[];
    netWorth: number;
    lastUpdated: string | null;
    recentTransactions: { id: number; date: string; payee: string; amount: number; category: string | null }[];
}>();

const owe = computed(() => -props.accounts.reduce((s, a) => s + Math.min(0, a.balance), 0));
const rows = computed(() => [
    ...props.accounts.map((a) => ({
        key: 'a' + a.id,
        name: a.name,
        type: a.type_label,
        value: a.balance as number | null,
        href: route('transactions.index', { account: a.id }),
    })),
    ...props.investments.map((a) => ({
        key: 'i' + a.id,
        name: a.name,
        type: a.kind_label,
        value: a.value,
        href: route('investments.index', { account: a.id }),
        invest: true,
    })),
]);
</script>

<template>
    <div class="flex flex-col gap-6 px-4 pt-2">
        <section class="rounded-2xl bg-card p-4">
            <div class="text-muted-foreground">Net worth</div>
            <div class="text-[calc(1.55rem*var(--text-scale))] font-bold tabular-nums leading-tight tracking-tight">{{ money(netWorth) }}</div>
            <div class="mt-3 grid grid-cols-2 gap-3 border-t pt-3">
                <div>
                    <div class="text-sm text-muted-foreground">You have</div>
                    <div class="text-lg font-semibold tabular-nums">{{ money(netWorth + owe) }}</div>
                </div>
                <div>
                    <div class="text-sm text-muted-foreground">You owe</div>
                    <div class="text-lg font-semibold tabular-nums" :class="owe ? 'text-red-600 dark:text-red-400' : ''">{{ money(owe) }}</div>
                </div>
            </div>
        </section>

        <Link :href="route('update')" class="flex min-h-[3.25rem] items-center gap-3 rounded-2xl bg-card px-3.5 py-2 active:bg-muted">
            <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                ><RefreshCw class="size-5" aria-hidden="true"
            /></span>
            <span class="min-w-0 flex-1">
                <span class="block font-semibold leading-snug">Update my accounts</span>
                <span v-if="lastUpdated" class="block text-sm text-muted-foreground">Last updated {{ dayOf(lastUpdated) }}</span>
            </span>
            <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
        </Link>

        <section>
            <div class="mb-2 flex items-baseline justify-between">
                <h2 class="text-xl font-bold">Accounts</h2>
                <Link :href="route('accounts.index')" class="py-1 pl-4 text-primary">Manage</Link>
            </div>
            <ul v-if="rows.length" class="divide-y overflow-hidden rounded-2xl bg-card">
                <li v-for="a in rows" :key="a.key">
                    <Link :href="a.href" class="flex min-h-[3.25rem] items-center gap-3 px-3.5 py-2 active:bg-muted">
                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                            ><component :is="accountIcon('invest' in a ? 'invest' : a.type)" class="size-5" aria-hidden="true"
                        /></span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold leading-snug">{{ a.name }}</span>
                            <span class="block truncate text-sm text-muted-foreground">{{ a.type }}</span>
                        </span>
                        <span class="font-semibold tabular-nums" :class="(a.value ?? 0) < 0 ? 'text-red-600 dark:text-red-400' : ''">{{
                            a.value === null ? '—' : money(a.value)
                        }}</span>
                    </Link>
                </li>
            </ul>
            <Link v-else :href="route('accounts.index')" class="block rounded-2xl bg-card p-4 text-primary">Add your first account</Link>
        </section>

        <section v-if="recentTransactions.length">
            <div class="mb-2 flex items-baseline justify-between">
                <h2 class="text-xl font-bold">Latest</h2>
                <Link :href="route('transactions.index')" class="py-1 pl-4 text-primary">See all</Link>
            </div>
            <ul class="divide-y overflow-hidden rounded-2xl bg-card">
                <li v-for="t in recentTransactions.slice(0, 5)" :key="t.id" class="flex min-h-[3.25rem] items-center gap-3 px-3.5 py-2">
                    <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                        ><component :is="categoryIcon(t.category)" class="size-5" aria-hidden="true"
                    /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-semibold leading-snug">{{ t.payee }}</span>
                        <span class="block truncate text-sm text-muted-foreground"
                            >{{ dayLabel(t.date) }}, {{ t.category?.split(' › ').pop() ?? 'Uncategorized' }}</span
                        >
                    </span>
                    <span class="font-semibold tabular-nums" :class="t.amount > 0 ? 'text-emerald-700 dark:text-emerald-400' : ''">{{
                        money(t.amount)
                    }}</span>
                </li>
            </ul>
        </section>
    </div>
</template>
