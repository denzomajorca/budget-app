<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import SplitParts, { type Part } from '@/components/SplitParts.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { groupByKind } from '@/lib/categories';
import { centsToInput, toCents, today } from '@/lib/money';
import { router, useForm } from '@inertiajs/vue3';
import { Split } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

export interface TxnSplit {
    label: string | null;
    amount: number;
    category_id: number | null;
    category: string | null;
}
export interface Txn {
    id: number;
    date: string;
    payee: string;
    amount: number;
    memo: string | null;
    account_id: number;
    category_id: number | null;
    splits: TxnSplit[];
}
export interface CategoryOption {
    id: number;
    label: string;
    parent_id: number | null;
    kind: string;
}

const props = defineProps<{
    transaction: Txn | null;
    accounts: { id: number; name: string; is_archived: boolean }[];
    categories: CategoryOption[];
    defaultAccount?: number | null;
}>();
const open = defineModel<boolean>('open', { required: true });

const confirmDelete = ref(false);
const form = useForm({
    account_id: null as number | null,
    date: today(),
    payee: '',
    direction: 'out',
    amount: '',
    category_id: null as number | null,
    memo: '',
    splits: [] as Part[],
});

watch(open, (isOpen) => {
    if (!isOpen) return;
    const t = props.transaction;
    form.clearErrors();
    confirmDelete.value = false;
    form.account_id = t?.account_id ?? props.defaultAccount ?? props.accounts.find((a) => !a.is_archived)?.id ?? null;
    form.date = t?.date ?? today();
    form.payee = t?.payee ?? '';
    form.direction = t && t.amount > 0 ? 'in' : 'out';
    form.amount = t ? centsToInput(t.amount) : '';
    form.category_id = t?.category_id ?? null;
    form.memo = t?.memo ?? '';
    form.splits = (t?.splits ?? []).map((s, i) => ({
        key: i,
        label: s.label ?? '',
        category_id: s.category_id,
        amount: centsToInput(s.amount),
        auto: false,
    }));
});

// Picking an income category switches the amount to money in, and back.
async function categoryPicked() {
    await nextTick();
    const kind = props.categories.find((c) => c.id === form.category_id)?.kind;
    if (kind === 'income') form.direction = 'in';
    else if (kind === 'expense') form.direction = 'out';
}

const total = computed(() => toCents(form.amount));
const partsReady = computed(
    () =>
        form.splits.length === 0 ||
        (form.splits.every((p) => toCents(p.amount) > 0) && form.splits.reduce((sum, p) => sum + toCents(p.amount), 0) === total.value),
);
function startSplit() {
    form.splits = [
        { key: 0, label: '', category_id: form.category_id, amount: '', auto: false },
        { key: 1, label: '', category_id: null, amount: '', auto: true },
    ];
}
function stopSplit() {
    form.category_id = form.splits[0]?.category_id ?? null;
    form.splits = [];
    form.clearErrors('splits');
}
/** Problems with the parts come back as "splits" or "splits.0.amount". */
const splitError = computed(() => Object.entries(form.errors).find(([k]) => k.startsWith('splits'))?.[1]);

function save() {
    const opts = { preserveScroll: true, onSuccess: () => (open.value = false) };
    if (props.transaction) form.put(route('transactions.update', props.transaction.id), opts);
    else form.post(route('transactions.store'), opts);
}
function destroy() {
    if (!props.transaction) return;
    router.delete(route('transactions.destroy', props.transaction.id), { preserveScroll: true, onSuccess: () => (open.value = false) });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90dvh] overflow-y-auto">
            <DialogHeader>
                <DialogTitle>{{ transaction ? 'Edit transaction' : 'Add a transaction' }}</DialogTitle>
                <DialogDescription>For adding or fixing one at a time. Use Import for bank files.</DialogDescription>
            </DialogHeader>
            <p v-if="accounts.length === 0" class="text-sm">Add an account first, on the Accounts page.</p>
            <form v-else id="txn-form" class="grid gap-4" @submit.prevent="save">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="t-date">Date</Label>
                        <Input id="t-date" v-model="form.date" type="date" required />
                        <InputError :message="form.errors.date" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="t-acct">Account</Label>
                        <NativeSelect id="t-acct" v-model="form.account_id">
                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </NativeSelect>
                        <InputError :message="form.errors.account_id" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="t-payee">Payee</Label>
                    <Input id="t-payee" v-model="form.payee" placeholder="Publix" required />
                    <InputError :message="form.errors.payee" />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <span class="text-sm font-medium">Type</span>
                        <div class="inline-flex rounded-md border p-0.5" role="group" aria-label="Money out or in">
                            <button
                                v-for="d in [
                                    ['out', 'Money out'],
                                    ['in', 'Money in'],
                                ]"
                                :key="d[0]"
                                type="button"
                                class="flex-1 rounded px-3 py-1.5 text-sm"
                                :class="form.direction === d[0] ? 'bg-primary text-primary-foreground' : 'text-muted-foreground'"
                                :aria-pressed="form.direction === d[0]"
                                @click="form.direction = d[0]"
                            >
                                {{ d[1] }}
                            </button>
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="t-amt">Amount</Label>
                        <Input id="t-amt" v-model="form.amount" inputmode="decimal" placeholder="0.00" required />
                        <InputError :message="form.errors.amount" />
                    </div>
                </div>
                <div v-if="form.splits.length" class="grid gap-2">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-sm font-medium">Split into parts</span>
                        <Button type="button" variant="ghost" size="sm" class="-mr-2" @click="stopSplit">Remove split</Button>
                    </div>
                    <SplitParts v-model="form.splits" :total="total" :categories="categories" />
                    <InputError :message="splitError" />
                </div>
                <div v-else class="grid gap-2">
                    <div class="flex items-center justify-between gap-2">
                        <Label for="t-cat">Category</Label>
                        <Button type="button" variant="outline" size="sm" :disabled="total === 0" @click="startSplit"
                            ><Split class="size-4" />Split</Button
                        >
                    </div>
                    <NativeSelect id="t-cat" v-model="form.category_id" @change="categoryPicked">
                        <option :value="null">Uncategorized</option>
                        <optgroup v-for="g in groupByKind(categories)" :key="g.kind" :label="g.title">
                            <option v-for="c in g.options" :key="c.id" :value="c.id">{{ c.parent_id ? ' ' : '' }}{{ c.label }}</option>
                        </optgroup>
                    </NativeSelect>
                    <InputError :message="form.errors.category_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="t-memo">Memo (optional)</Label>
                    <Input id="t-memo" v-model="form.memo" />
                    <InputError :message="form.errors.memo" />
                </div>
            </form>
            <div
                v-if="transaction && confirmDelete"
                class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"
            >
                Delete this transaction?
                <div class="mt-2 flex gap-2">
                    <Button variant="destructive" size="sm" @click="destroy">Yes, delete</Button>
                    <Button variant="outline" size="sm" @click="confirmDelete = false">Keep it</Button>
                </div>
            </div>
            <DialogFooter class="gap-2 sm:justify-between">
                <Button
                    v-if="transaction && !confirmDelete"
                    type="button"
                    variant="ghost"
                    class="text-red-600 dark:text-red-400"
                    @click="confirmDelete = true"
                    >Delete</Button
                >
                <span v-else />
                <Button v-if="accounts.length" type="submit" form="txn-form" :disabled="form.processing || !partsReady">Save</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
