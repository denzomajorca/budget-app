<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import type { CategoryOption } from '@/components/TransactionDialog.vue';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { groupByKind } from '@/lib/categories';
import { categoryIcon } from '@/lib/categoryIcons';
import { today } from '@/lib/money';
import { useForm } from '@inertiajs/vue3';
import { Delete } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Options {
    accounts: { id: number; name: string }[];
    account_id: number | null;
    categories: (CategoryOption & { name: string })[];
    frequent: number[];
}

const open = defineModel<boolean>('open', { required: true });
const options = ref<Options | null>(null);
const failed = ref(false);
const form = useForm({
    account_id: null as number | null,
    date: today(),
    payee: '',
    direction: 'out' as 'out' | 'in',
    amount: '',
    category_id: null as number | null,
    memo: '',
});

async function load() {
    failed.value = false;
    try {
        const r = await fetch(route('quick-add'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.status === 401) return window.location.assign(route('login'));
        if (!r.ok) throw new Error(String(r.status));
        const data: Options = await r.json();
        options.value = data;
        if (!data.accounts.some((a) => a.id === form.account_id)) form.account_id = data.account_id ?? data.accounts[0]?.id ?? null;
    } catch {
        failed.value = true;
    }
}

watch(open, (isOpen) => {
    if (!isOpen) return;
    form.clearErrors();
    Object.assign(form, { date: today(), payee: '', direction: 'out', amount: '', category_id: null });
    load();
});

const categories = computed(() => options.value?.categories ?? []);
const picked = computed(() => categories.value.find((c) => c.id === form.category_id) ?? null);
/** The ones used most, plus whichever was picked from the full list. */
const chips = computed(() => {
    const often = (options.value?.frequent ?? []).map((id) => categories.value.find((c) => c.id === id)).filter((c) => !!c);
    return picked.value && !often.includes(picked.value) ? [picked.value, ...often] : often;
});
function pick(id: number | null) {
    form.category_id = id;
    const kind = picked.value?.kind;
    if (kind === 'income') form.direction = 'in';
    else if (kind === 'expense') form.direction = 'out';
}

function press(key: string) {
    const a = form.amount;
    if (key === '<') form.amount = a.slice(0, -1);
    else if (key === '.') form.amount = a.includes('.') ? a : (a || '0') + '.';
    else if (!/\.\d\d$/.test(a) && (a.includes('.') || a.length < 7)) form.amount = (a === '0' ? '' : a) + key;
}
const shown = computed(() => {
    const [whole, cents] = (form.amount || '0').split('.');
    return '$' + Number(whole).toLocaleString('en-US') + (cents === undefined ? '' : '.' + cents);
});
const ready = computed(() => Number(form.amount) > 0 && form.account_id !== null && !form.processing);

function save() {
    form.transform((d) => ({ ...d, payee: d.payee.trim() || picked.value?.name || (d.direction === 'in' ? 'Money in' : 'Expense') })).post(
        route('transactions.store'),
        { preserveScroll: true, preserveState: true, onSuccess: () => (open.value = false) },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[96dvh] gap-3 overflow-y-auto" @open-auto-focus.prevent>
            <DialogTitle class="text-lg font-bold">Add a transaction</DialogTitle>
            <DialogDescription class="sr-only">Type an amount, pick a category and save.</DialogDescription>

            <p v-if="failed" class="rounded-xl bg-secondary p-3">
                Couldn't load your accounts. Check your connection.
                <button type="button" class="font-semibold text-primary" @click="load">Try again</button>
            </p>
            <p v-else-if="options && !options.accounts.length" class="rounded-xl bg-secondary p-3">Add an account first: More, then Accounts.</p>

            <div class="mx-auto flex rounded-full bg-secondary p-1 text-sm font-semibold" role="group" aria-label="Money out or in">
                <button
                    v-for="d in [
                        ['out', 'Money out'],
                        ['in', 'Money in'],
                    ] as const"
                    :key="d[0]"
                    type="button"
                    class="min-h-9 rounded-full px-4"
                    :class="form.direction === d[0] ? 'bg-primary text-primary-foreground' : 'text-muted-foreground'"
                    :aria-pressed="form.direction === d[0]"
                    @click="form.direction = d[0]"
                >
                    {{ d[1] }}
                </button>
            </div>
            <output
                class="block text-center text-[calc(3rem*var(--text-scale))] font-bold tabular-nums leading-none tracking-tight"
                aria-label="Amount"
                >{{ shown }}</output
            >

            <div class="-mx-[1.1rem] flex gap-2 overflow-x-auto px-[1.1rem] py-0.5 [scrollbar-width:none]">
                <button
                    v-for="c in chips"
                    :key="c.id"
                    type="button"
                    class="flex h-11 shrink-0 items-center gap-2 rounded-full px-3.5 font-semibold"
                    :class="form.category_id === c.id ? 'bg-primary text-primary-foreground' : 'bg-secondary'"
                    :aria-pressed="form.category_id === c.id"
                    @click="pick(form.category_id === c.id ? null : c.id)"
                >
                    <component :is="categoryIcon(c.label)" class="size-5" aria-hidden="true" />{{ c.name }}
                </button>
                <label class="relative flex h-11 shrink-0 items-center rounded-full bg-secondary px-3.5 font-semibold">
                    All categories
                    <select
                        class="absolute inset-0 w-full opacity-0"
                        aria-label="All categories"
                        :value="form.category_id ?? ''"
                        @change="pick(Number(($event.target as HTMLSelectElement).value) || null)"
                    >
                        <option value="">Uncategorized</option>
                        <optgroup v-for="g in groupByKind(categories)" :key="g.kind" :label="g.title">
                            <option v-for="c in g.options" :key="c.id" :value="c.id">{{ c.label }}</option>
                        </optgroup>
                    </select>
                </label>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <input
                    v-model="form.payee"
                    class="h-11 w-full min-w-0 rounded-xl border-transparent bg-secondary px-3"
                    placeholder="Where?"
                    aria-label="Payee"
                    maxlength="255"
                    autocomplete="off"
                />
                <NativeSelect v-model="form.account_id" class="h-11 min-w-0 rounded-xl py-0" aria-label="Account">
                    <option v-for="a in options?.accounts ?? []" :key="a.id" :value="a.id">{{ a.name }}</option>
                </NativeSelect>
            </div>

            <div class="grid grid-cols-3 gap-1.5">
                <button
                    v-for="k in ['1', '2', '3', '4', '5', '6', '7', '8', '9', '.', '0', '<']"
                    :key="k"
                    type="button"
                    class="grid h-[2.7rem] touch-manipulation place-items-center rounded-xl bg-secondary text-[calc(1.4rem*var(--text-scale))] font-medium active:bg-accent"
                    :aria-label="k === '<' ? 'Delete the last digit' : undefined"
                    @click="press(k)"
                >
                    <Delete v-if="k === '<'" class="size-6" /><template v-else>{{ k }}</template>
                </button>
            </div>
            <p v-if="form.hasErrors" class="text-sm text-red-600 dark:text-red-400">{{ Object.values(form.errors)[0] }}</p>
            <button
                type="button"
                class="h-[3.1rem] rounded-2xl bg-primary text-[calc(1.05rem*var(--text-scale))] font-bold text-primary-foreground disabled:opacity-40"
                :disabled="!ready"
                @click="save"
            >
                Save
            </button>
        </DialogContent>
    </Dialog>
</template>
