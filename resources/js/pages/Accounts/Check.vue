<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { centsToInput, money, shortDate } from '@/lib/money';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Row {
    id: number;
    date: string;
    payee: string;
    amount: number;
    category: string | null;
    file: string | null;
    other_account: string | null;
}

const props = defineProps<{
    account: { id: number; name: string; type_label: string; is_debt: boolean; opening_balance: number; opening_date: string | null; balance: number; transactions_count: number };
    as_of: string;
    bank: number | null;
    app_balance: number;
    after: number;
    before_opening: Row[];
    months: { month: string; in: number; out: number; end: number; count: number }[];
    repeats: { count: number; extra: number; rows: Row[] }[];
    near: [Row, Row][];
    files: { id: number; file_name: string; first_date: string | null; last_date: string | null; rows: number; total: number; overlaps: string[] }[];
    transfers: { account: string; in: number; out: number; count: number }[];
    unpaired: Row[];
}>();

const asOf = ref(props.as_of);
const bankInput = ref(props.bank === null ? '' : (props.bank < 0 && !props.account.is_debt ? '-' : '') + centsToInput(props.bank));
const compare = () => router.get(route('accounts.check', props.account.id), { as_of: asOf.value, bank: bankInput.value || undefined }, { preserveScroll: true });

const gap = computed(() => (props.bank === null ? null : props.app_balance - props.bank));
const repeatTotal = computed(() => props.repeats.reduce((s, r) => s + r.extra, 0));
const unpairedTotal = computed(() => props.unpaired.reduce((s, r) => s + r.amount, 0));
const monthName = (ym: string) => {
    const [y, m] = ym.split('-').map(Number);
    return new Date(y, m - 1, 1).toLocaleDateString('en-US', { month: 'short', year: 'numeric' });
};
const showMonths = ref(12);
const txLink = (r: Row) => route('transactions.index', { account: props.account.id, from: r.date, to: r.date });
</script>

<template>
    <Head :title="'Check ' + account.name" />
    <AppLayout :breadcrumbs="[{ title: 'Accounts', href: '/accounts' }]">
        <div class="mx-auto flex w-full min-w-0 max-w-5xl flex-1 flex-col gap-4 p-4">
            <div>
                <h1 class="text-xl font-semibold">Check {{ account.name }}</h1>
                <p class="text-sm text-muted-foreground">
                    Compare with your bank and find the rows that throw the balance off. Nothing here changes your data.
                </p>
            </div>

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Compare with your bank</CardTitle>
                    <CardDescription>Type what your bank shows and for which date.</CardDescription>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <form class="grid gap-2 sm:grid-cols-[1fr_1fr_auto]" @submit.prevent="compare">
                        <Input v-model="bankInput" inputmode="decimal" :placeholder="account.is_debt ? 'Amount owed' : 'Bank balance'" aria-label="Bank balance" />
                        <Input v-model="asOf" type="date" aria-label="On this date" required />
                        <Button type="submit" variant="outline">Compare</Button>
                    </form>
                    <div class="grid gap-1 text-sm">
                        <div class="flex justify-between">
                            <span>This app on {{ shortDate(as_of) }}</span><span class="tabular-nums">{{ money(app_balance) }}</span>
                        </div>
                        <div v-if="props.bank !== null" class="flex justify-between">
                            <span>Your bank</span><span class="tabular-nums">{{ money(props.bank) }}</span>
                        </div>
                        <div v-if="gap !== null" class="flex justify-between font-medium" :class="gap === 0 ? 'text-green-700 dark:text-green-400' : 'text-red-600 dark:text-red-400'">
                            <span>{{ gap === 0 ? 'They match' : gap > 0 ? 'The app is higher by' : 'The app is lower by' }}</span
                            ><span v-if="gap !== 0" class="tabular-nums">{{ money(Math.abs(gap)) }}</span>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Starting balance {{ money(account.opening_balance) }}<template v-if="account.opening_date"> on {{ shortDate(account.opening_date) }}</template>.
                            <template v-if="after"> Rows after this date add {{ money(after) }} more, for {{ money(account.balance) }} today.</template>
                        </p>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Possible repeats</CardTitle>
                    <CardDescription>
                        <template v-if="repeats.length">
                            Same day, amount and payee more than once. If they're real repeats, they add {{ money(repeatTotal) }}.
                        </template>
                        <template v-else>No row appears twice on the same day.</template>
                    </CardDescription>
                </CardHeader>
                <CardContent v-if="repeats.length" class="p-0">
                    <ul class="divide-y text-sm">
                        <li v-for="(g, i) in repeats" :key="i" class="flex flex-wrap items-center gap-x-3 px-6 py-2">
                            <span class="w-28 text-muted-foreground">{{ shortDate(g.rows[0].date) }}</span>
                            <span class="min-w-0 flex-1 truncate">{{ g.rows[0].payee }} <span class="text-muted-foreground">×{{ g.count }}</span></span>
                            <span class="tabular-nums">{{ money(g.rows[0].amount) }}</span>
                            <Link :href="txLink(g.rows[0])" class="text-muted-foreground underline-offset-4 hover:underline">See</Link>
                        </li>
                    </ul>
                </CardContent>
            </Card>

            <Card v-if="near.length">
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Same payment, a few days apart, from two files</CardTitle>
                    <CardDescription>Often one payment that came in twice because the bank dated it differently in each file.</CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <ul class="divide-y text-sm">
                        <li v-for="(p, i) in near" :key="i" class="flex flex-wrap items-center gap-x-3 px-6 py-2">
                            <span class="w-52 text-muted-foreground">{{ shortDate(p[0].date) }} and {{ shortDate(p[1].date) }}</span>
                            <span class="min-w-0 flex-1 truncate">{{ p[0].payee }}</span>
                            <span class="tabular-nums">{{ money(p[0].amount) }}</span>
                        </li>
                    </ul>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Transfers</CardTitle>
                    <CardDescription>
                        Money moved to and from your other accounts.
                        <template v-if="unpaired.length">
                            {{ unpaired.length }} {{ unpaired.length === 1 ? 'transfer has' : 'transfers have' }} no other side ({{ money(unpairedTotal) }}).
                        </template>
                    </CardDescription>
                </CardHeader>
                <CardContent class="grid gap-3 p-0 pb-4">
                    <table v-if="transfers.length" class="w-full text-sm">
                        <thead class="text-left text-muted-foreground">
                            <tr>
                                <th class="px-6 py-1 font-medium">With</th>
                                <th class="px-2 py-1 text-right font-medium">In</th>
                                <th class="px-6 py-1 text-right font-medium">Out</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="t in transfers" :key="t.account">
                                <td class="px-6 py-1.5">{{ t.account }} <span class="text-muted-foreground">({{ t.count }})</span></td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(t.in) }}</td>
                                <td class="px-6 py-1.5 text-right tabular-nums">{{ money(t.out) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <ul v-if="unpaired.length" class="divide-y border-t text-sm">
                        <li v-for="r in unpaired" :key="r.id" class="flex flex-wrap items-center gap-x-3 px-6 py-2">
                            <span class="w-28 text-muted-foreground">{{ shortDate(r.date) }}</span>
                            <span class="min-w-0 flex-1 truncate">{{ r.payee }} <span class="text-muted-foreground">· {{ r.category }}</span></span>
                            <span class="tabular-nums">{{ money(r.amount) }}</span>
                        </li>
                    </ul>
                    <Link
                        v-if="unpaired.length"
                        :href="route('transactions.index', { account: account.id, transfers: 'unpaired' })"
                        class="px-6 text-sm underline-offset-4 hover:underline"
                        >Pair them on the Transactions page</Link
                    >
                </CardContent>
            </Card>

            <Card v-if="before_opening.length">
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Rows dated before the starting balance</CardTitle>
                    <CardDescription>
                        The starting balance is for {{ account.opening_date ? shortDate(account.opening_date) : '' }}, but {{ before_opening.length }} rows are older.
                        They are counted twice: once in the starting balance and once as rows. Set the balance again from the account to fix this.
                    </CardDescription>
                </CardHeader>
            </Card>

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Files imported into this account</CardTitle>
                    <CardDescription>Files whose dates overlap are where repeats usually come from.</CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <ul class="divide-y text-sm">
                        <li v-for="f in files" :key="f.id" class="grid gap-0.5 px-6 py-2">
                            <div class="flex flex-wrap justify-between gap-x-3">
                                <span class="min-w-0 truncate font-medium">{{ f.file_name }}</span>
                                <span class="tabular-nums">{{ f.rows }} rows · {{ money(f.total) }}</span>
                            </div>
                            <div class="text-muted-foreground">
                                <template v-if="f.first_date && f.last_date">{{ shortDate(f.first_date) }} to {{ shortDate(f.last_date) }}</template>
                                <span v-if="f.overlaps.length" class="text-amber-700 dark:text-amber-400"> · overlaps {{ f.overlaps.join(', ') }}</span>
                            </div>
                        </li>
                        <li v-if="!files.length" class="px-6 py-2 text-muted-foreground">No imported files.</li>
                    </ul>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">Month by month</CardTitle>
                    <CardDescription>Compare a month's end balance with that month's bank statement to find where the gap starts.</CardDescription>
                </CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted-foreground">
                            <tr>
                                <th class="px-6 py-1 font-medium">Month</th>
                                <th class="px-2 py-1 text-right font-medium">In</th>
                                <th class="px-2 py-1 text-right font-medium">Out</th>
                                <th class="px-6 py-1 text-right font-medium">End balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="m in months.slice(0, showMonths)" :key="m.month">
                                <td class="px-6 py-1.5">{{ monthName(m.month) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(m.in) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(m.out) }}</td>
                                <td class="px-6 py-1.5 text-right font-medium tabular-nums">{{ money(m.end) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <div v-if="months.length > showMonths" class="px-6 py-3">
                        <Button variant="outline" size="sm" @click="showMonths += 24">Show older months</Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
