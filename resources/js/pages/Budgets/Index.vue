<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import PhoneBudgetSheet from '@/components/phone/PhoneBudgetSheet.vue';
import PhoneBudgets from '@/components/phone/PhoneBudgets.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { centsToInput, money } from '@/lib/money';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronDown, ChevronLeft, ChevronRight, ChevronUp, GripVertical, ListChecks, Wand2 } from 'lucide-vue-next';
import Sortable from 'sortablejs';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

interface Row {
    category_id: number;
    name: string;
    is_main: boolean;
    budget: number | null;
    spent: number;
    average: number;
    frequency: string | null;
    per_payment: number | null;
    per_month: number | null;
    due_on: string | null;
    payments: string[];
    due: boolean;
}
interface Guess {
    frequency: string;
    due_on: string | null;
    amount: number;
    source: 'plan' | 'history';
}
interface Line extends Row {
    parent: string | null;
    hidden: boolean | null;
    position: number | null;
}
interface Group {
    id: number;
    name: string;
    has_children: boolean;
    budget: number;
    spent: number;
    average: number;
    rows: Row[];
}

const props = defineProps<{
    month: string;
    monthStart: string;
    monthEnd: string;
    isCurrent: boolean;
    daysLeft: number | null;
    groups: Group[];
    lines: Line[];
    totals: { budget: number; spent: number; unbudgeted: number; uncategorized: number };
    frequencies: Record<string, string>;
    guesses: Record<number, Guess>;
}>();

const label = computed(() => {
    const [y, m] = props.month.split('-').map(Number);
    return new Date(y, m - 1, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
});
function shift(n: number) {
    const [y, m] = props.month.split('-').map(Number);
    const d = new Date(y, m - 1 + n, 1);
    router.get(route('budgets.index'), { month: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }, { preserveScroll: true });
}

const used = (r: Row) => r.budget !== null || r.spent !== 0 || r.average > 0;
/** Shown unless you hid it; lines you never chose show when they have a budget or spending. */
const isShown = (l: Line) => (l.hidden === null ? used(l) : !l.hidden);

// Sorting: your own order, or by a column. Remembered on this device.
type SortKey = 'mine' | 'name' | 'budget' | 'spent' | 'left';
const readSort = (): [SortKey, 'asc' | 'desc'] => {
    try {
        const v = JSON.parse(localStorage.getItem('budgets.sort') ?? 'null');
        if (Array.isArray(v)) return v as [SortKey, 'asc' | 'desc'];
    } catch {
        /* private window */
    }
    return ['mine', 'asc'];
};
const [k0, d0] = readSort();
const sortKey = ref<SortKey>(k0);
const sortDir = ref<'asc' | 'desc'>(d0);
watch([sortKey, sortDir], () => {
    try {
        localStorage.setItem('budgets.sort', JSON.stringify([sortKey.value, sortDir.value]));
    } catch {
        /* private window */
    }
});
function sortBy(k: SortKey) {
    if (k === 'mine') {
        sortKey.value = 'mine';
        sortDir.value = 'asc';
        return;
    }
    // Names start A–Z; amounts start with the biggest. Clicking again flips it.
    const first = k === 'name' || k === 'left' ? 'asc' : 'desc';
    sortDir.value = sortKey.value === k ? (sortDir.value === 'asc' ? 'desc' : 'asc') : first;
    sortKey.value = k;
}
const lineLabel = (l: Line) => (l.parent ? `${l.name} (${l.parent})` : l.name);
const sortValue = (l: Line, k: SortKey): string | number =>
    k === 'name' ? lineLabel(l).toLowerCase() : k === 'budget' ? (l.budget ?? -1) : k === 'spent' ? l.spent : l.budget === null ? -Infinity : left(l);

// The order you set (kept locally while you edit, saved to the server).
const order = ref<number[]>(props.lines.map((l) => l.category_id));
watch(
    () => props.lines,
    (ls) => {
        const ids = ls.map((l) => l.category_id);
        // Keep your current order; add any new lines at the end.
        order.value = [...order.value.filter((id) => ids.includes(id)), ...ids.filter((id) => !order.value.includes(id))];
    },
);
const byId = computed(() => new Map(props.lines.map((l) => [l.category_id, l])));
const ordered = computed(() => {
    const list = order.value.map((id) => byId.value.get(id)).filter((l): l is Line => !!l);
    if (sortKey.value === 'mine') return list;
    const dir = sortDir.value === 'asc' ? 1 : -1;
    return [...list].sort((a, b) => {
        const x = sortValue(a, sortKey.value);
        const y = sortValue(b, sortKey.value);
        return x < y ? -dir : x > y ? dir : 0;
    });
});
const editing = ref(false);
// While arranging: shown lines first (in your order), then the hidden ones.
// "How often" form for one line (it stays in the list while open).
const often = ref<{ id: number; frequency: string; due_on: string; amount: string; source: string | null } | null>(null);
// Lines with nothing due and nothing spent this month (a yearly bill in another month) wait in their own list.
const resting = (l: Line) => !l.due && l.spent === 0;
const shownLines = computed(() =>
    editing.value
        ? [...ordered.value.filter(isShown), ...ordered.value.filter((l) => !isShown(l))]
        : ordered.value.filter((l) => isShown(l) && (!resting(l) || often.value?.id === l.category_id)),
);
const notDue = computed(() => ordered.value.filter((l) => isShown(l) && resting(l) && often.value?.id !== l.category_id));
const showNotDue = ref(false);
const firstHidden = computed(() => (editing.value ? shownLines.value.findIndex((l) => !isShown(l)) : -1));
const shownTotals = computed(() => {
    const ls = ordered.value.filter(isShown);
    return {
        budget: ls.reduce((s, l) => s + (l.budget ?? 0), 0),
        spent: ls.reduce((s, l) => s + l.spent, 0),
        count: ls.length,
    };
});

function saveLayout(payload: { order?: number[]; hidden?: Record<number, boolean> }) {
    router.post(route('budgets.layout'), payload, { preserveScroll: true, preserveState: true });
}
function toggleShown(l: Line) {
    const hide = isShown(l);
    // The line goes to the boundary: last of the shown lines, or first of the hidden ones.
    const others = shownLines.value.filter((x) => x.category_id !== l.category_id);
    const ids = [...others.filter(isShown), l, ...others.filter((x) => !isShown(x))].map((x) => x.category_id);
    order.value = ids;
    saveLayout({ hidden: { [l.category_id]: hide }, order: ids });
}
/** Move a shown line among the shown lines. */
function move(l: Line, by: number) {
    const ids = shownLines.value.map((x) => x.category_id);
    const i = ids.indexOf(l.category_id);
    const j = i + by;
    const lastShown = firstHidden.value === -1 ? ids.length - 1 : firstHidden.value - 1;
    if (j < 0 || j > lastShown) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    order.value = ids;
    saveLayout({ order: ids });
}
function startEditing() {
    sortKey.value = 'mine';
    sortDir.value = 'asc';
    editing.value = true;
}

// Drag to reorder while customizing (works with touch too).
const listEl = ref<HTMLElement | null>(null);
let sortable: Sortable | null = null;
watch([editing, listEl], async () => {
    sortable?.destroy();
    sortable = null;
    await nextTick();
    if (!editing.value || !listEl.value) return;
    sortable = Sortable.create(listEl.value, {
        handle: '[data-drag]',
        animation: 150,
        delay: 0,
        ghostClass: 'opacity-40',
        onEnd: (e) => {
            if (e.oldIndex === undefined || e.newIndex === undefined || e.oldIndex === e.newIndex) return;
            const ids = shownLines.value.map((x) => x.category_id);
            const [moved] = ids.splice(e.oldIndex, 1);
            ids.splice(e.newIndex, 0, moved);
            // Let Vue redraw the list from the new order rather than keep Sortable's DOM move.
            const el = e.item;
            el.parentNode?.removeChild(el);
            e.from.insertBefore(el, e.from.children[e.oldIndex] ?? null);
            order.value = ids;
            saveLayout({ order: ids });
        },
    });
});
onBeforeUnmount(() => sortable?.destroy());
const hasEmptyWithAverage = computed(() => props.lines.some((r) => r.budget === null && r.average > 0));

const saving = ref<number | null>(null);
/** The amount you type: one payment for lines that aren't monthly. */
const typed = (r: Row) => (r.per_payment === null ? '' : centsToInput(r.per_payment));
function save(r: Row, e: Event) {
    const value = (e.target as HTMLInputElement).value.trim();
    const current = typed(r);
    if (value === current) return;
    saving.value = r.category_id;
    router.put(
        route('budgets.update'),
        { category_id: r.category_id, amount: value },
        { preserveScroll: true, preserveState: true, onFinish: () => (saving.value = null) },
    );
}
// "How often" form for one line.
const oftenError = ref<string | null>(null);
function openOften(r: Row) {
    const g = r.frequency === null || r.frequency === '1m' ? props.guesses[r.category_id] : undefined;
    const frequency = g?.frequency ?? r.frequency ?? '1m';
    oftenError.value = null;
    often.value = {
        id: r.category_id,
        frequency,
        due_on: g?.due_on ?? r.due_on ?? r.payments[0] ?? '',
        amount: g && (r.per_payment === null || g.frequency !== '1m') ? centsToInput(g.amount) : typed(r),
        source: g ? g.source : null,
    };
}
function saveOften(done?: () => void) {
    const f = often.value;
    if (!f) return;
    if (f.frequency !== '1m' && !f.due_on) {
        oftenError.value = 'Pick the date of one payment.';
        return;
    }
    saving.value = f.id;
    router.put(
        route('budgets.update'),
        { category_id: f.id, amount: f.amount.trim(), frequency: f.frequency, due_on: f.frequency === '1m' ? null : f.due_on },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                often.value = null;
                done?.();
            },
            onError: (e) => (oftenError.value = Object.values(e)[0] ?? 'Could not save.'),
            onFinish: () => (saving.value = null),
        },
    );
}
const shortDate = (d: string) => new Date(d + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
const monthName = (d: string) => new Date(d + 'T00:00:00').toLocaleDateString('en-US', { month: 'long' });
/** Next payment date after this month, for lines resting this month. */
function nextDue(r: Row): string | null {
    if (!r.due_on || !r.frequency) return null;
    const n = parseInt(r.frequency);
    const after = new Date(props.monthEnd + 'T00:00:00');
    let d = new Date(r.due_on + 'T00:00:00');
    for (let i = 0; i < 1000 && d <= after; i++) {
        d = r.frequency.endsWith('w')
            ? new Date(d.getFullYear(), d.getMonth(), d.getDate() + 7 * n)
            : new Date(d.getFullYear(), d.getMonth() + n, Math.min(new Date(r.due_on + 'T00:00:00').getDate(), 28));
    }
    return d > after ? d.toLocaleDateString('en-US', { month: 'long', year: 'numeric' }) : null;
}
function scheduleText(r: Row): string | null {
    if (!r.frequency || r.frequency === '1m' || r.per_payment === null) return null;
    const name = props.frequencies[r.frequency] ?? r.frequency;
    if (r.frequency.endsWith('w')) {
        const n = r.payments.length;
        return `${name} · ${n} ${n === 1 ? 'payment' : 'payments'} of ${money(r.per_payment)} this month`;
    }
    if (r.payments.length) return `${name} · due ${shortDate(r.payments[0])}`;
    const next = nextDue(r);
    return `${name} · not due this month${next ? ', next in ' + next : ''}`;
}

// Phones: tapping a line opens a sheet with its amount and schedule.
const phoneLine = ref<Line | null>(null);
function openOnPhone(l: Line) {
    oftenError.value = null;
    often.value = { id: l.category_id, frequency: l.frequency ?? '1m', due_on: l.due_on ?? l.payments[0] ?? '', amount: typed(l), source: null };
    phoneLine.value = l;
}
function closeOnPhone() {
    phoneLine.value = null;
    often.value = null;
}

function fill() {
    router.post(route('budgets.fill'), { month: props.month }, { preserveScroll: true });
}

const pct = (spent: number, budget: number) => (budget > 0 ? Math.min(100, Math.round((spent / budget) * 100)) : spent > 0 ? 100 : 0);
const barColor = (spent: number, budget: number) =>
    spent > budget ? 'bg-red-500' : budget > 0 && spent / budget > 0.85 ? 'bg-amber-500' : 'bg-emerald-600';
const left = (r: { budget: number | null; spent: number }) => (r.budget ?? 0) - r.spent;
const txLink = (categoryId: number) => route('transactions.index', { category: categoryId, from: props.monthStart, to: props.monthEnd });
</script>

<template>
    <Head title="Budgets" />
    <AppLayout :breadcrumbs="[{ title: 'Budgets', href: '/budgets' }]">
        <div class="mx-auto flex w-full max-w-5xl flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="max-md:hidden">
                    <h1 class="text-xl font-semibold">Budgets</h1>
                    <p class="text-sm text-muted-foreground">
                        An amount for each subcategory, every month or on its own schedule. Choose which lines to show and put them in your own order.
                    </p>
                </div>
                <div class="flex items-center gap-1 max-md:w-full max-md:justify-between">
                    <Button variant="outline" size="icon" aria-label="Previous month" @click="shift(-1)"><ChevronLeft class="size-4" /></Button>
                    <span class="min-w-36 text-center font-medium">{{ label }}</span>
                    <Button variant="outline" size="icon" aria-label="Next month" @click="shift(1)"><ChevronRight class="size-4" /></Button>
                </div>
            </div>

            <div class="hidden gap-4 md:grid md:grid-cols-3">
                <Card>
                    <CardHeader class="pb-2"
                        ><CardDescription>Budgeted</CardDescription
                        ><CardTitle class="text-2xl tabular-nums">{{ money(totals.budget) }}</CardTitle></CardHeader
                    >
                </Card>
                <Card>
                    <CardHeader class="pb-2"
                        ><CardDescription>Spent</CardDescription
                        ><CardTitle class="text-2xl tabular-nums">{{ money(totals.spent) }}</CardTitle></CardHeader
                    >
                    <CardContent v-if="totals.unbudgeted" class="text-sm text-muted-foreground"
                        >{{ money(totals.unbudgeted) }} of it has no budget</CardContent
                    >
                </Card>
                <Card>
                    <CardHeader class="pb-2">
                        <CardDescription>{{ totals.budget - totals.spent >= 0 ? 'Left' : 'Over' }}</CardDescription>
                        <CardTitle class="text-2xl tabular-nums" :class="totals.budget - totals.spent < 0 ? 'text-red-600 dark:text-red-400' : ''">
                            {{ money(Math.abs(totals.budget - totals.spent)) }}
                        </CardTitle>
                    </CardHeader>
                    <CardContent v-if="daysLeft" class="text-sm text-muted-foreground"
                        >{{ daysLeft }} {{ daysLeft === 1 ? 'day' : 'days' }} left this month</CardContent
                    >
                </Card>
            </div>

            <PhoneBudgets
                class="md:hidden"
                :editing="editing"
                :lines="shownLines"
                :not-due="notDue"
                :totals="totals"
                :days-left="daysLeft"
                :month-label="label"
                :schedule-text="scheduleText"
                :next-due="nextDue"
                @pick="openOnPhone"
            />

            <div class="flex flex-wrap items-center gap-3">
                <Button v-if="hasEmptyWithAverage && !editing" variant="outline" @click="fill"
                    ><Wand2 class="size-4" />Fill empty budgets from my averages</Button
                >
                <Button :variant="editing ? 'default' : 'outline'" @click="editing ? (editing = false) : startEditing()">
                    <ListChecks class="size-4" />{{ editing ? 'Done' : 'Choose and arrange lines' }}
                </Button>
                <NativeSelect
                    v-if="!editing"
                    class="h-9 w-auto sm:hidden"
                    aria-label="Sort by"
                    :model-value="sortKey + ':' + sortDir"
                    @change="
                        (e: Event) => {
                            const [k, d] = (e.target as HTMLSelectElement).value.split(':');
                            sortKey = k as SortKey;
                            sortDir = d as 'asc' | 'desc';
                        }
                    "
                >
                    <option value="mine:asc">My order</option>
                    <option value="name:asc">Name A–Z</option>
                    <option value="budget:desc">Budget, high to low</option>
                    <option value="spent:desc">Spent, high to low</option>
                    <option value="left:asc">Left, least first</option>
                </NativeSelect>
                <span v-if="totals.uncategorized && !editing" class="text-sm text-muted-foreground">
                    <Link :href="route('transactions.index', { category: 'none', from: monthStart, to: monthEnd })" class="underline"
                        >{{ money(totals.uncategorized) }} uncategorized</Link
                    >
                    isn't counted here.
                </span>
            </div>

            <p v-if="editing" class="rounded-md border bg-muted/40 p-3 text-sm">
                Tick the lines you want to see; hidden ones wait at the bottom. Drag
                <GripVertical class="inline size-4 align-text-bottom" /> to move a line, or use the arrows. Changes save as you go. Hidden lines still
                count in the totals at the top.
            </p>

            <Card v-if="shownLines.length === 0" class="max-md:hidden">
                <CardContent class="p-6 text-sm text-muted-foreground"
                    >No lines to show for {{ label }}. Press "Choose and arrange lines" to pick the ones you want.</CardContent
                >
            </Card>

            <Card v-else class="overflow-hidden" :class="editing ? '' : 'max-md:hidden'">
                <div
                    class="hidden items-center gap-x-4 border-b bg-muted/40 px-4 py-2 text-xs text-muted-foreground sm:grid"
                    :class="editing ? 'grid-cols-[4.5rem_1fr_7rem_7rem_7rem]' : 'grid-cols-[1fr_7rem_7rem_7rem]'"
                >
                    <span v-if="editing">Show</span>
                    <template
                        v-for="[k, l, right] in [
                            ['name', 'Category', false],
                            ['budget', 'Budget', true],
                            ['spent', 'Spent', true],
                            ['left', 'Left', true],
                        ] as [SortKey, string, boolean][]"
                        :key="k"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 hover:text-foreground disabled:pointer-events-none"
                            :class="[right ? 'justify-end' : '', sortKey === k ? 'text-foreground' : '']"
                            :disabled="editing"
                            @click="sortBy(k)"
                        >
                            {{ l }}
                            <template v-if="!editing">
                                <ArrowUp v-if="sortKey === k && sortDir === 'asc'" class="size-3.5" />
                                <ArrowDown v-else-if="sortKey === k" class="size-3.5" />
                                <ArrowUpDown v-else class="size-3.5 opacity-40" />
                            </template>
                        </button>
                    </template>
                </div>
                <div v-if="sortKey !== 'mine' && !editing" class="border-b px-4 py-1.5 text-xs text-muted-foreground">
                    Sorted by {{ sortKey }}.
                    <button type="button" class="underline" @click="sortBy('mine')">Back to my order</button>
                </div>
                <ul ref="listEl" class="divide-y" data-budget-lines>
                    <li
                        v-for="(r, i) in shownLines"
                        :key="r.category_id"
                        class="grid items-center gap-x-4 gap-y-1 px-4 py-2"
                        :class="[
                            editing
                                ? 'grid-cols-[4.5rem_1fr] sm:grid-cols-[4.5rem_1fr_7rem_7rem_7rem]'
                                : 'grid-cols-[1fr_6.5rem] sm:grid-cols-[1fr_7rem_7rem_7rem]',
                            editing && !isShown(r) ? 'opacity-50' : '',
                            i === firstHidden && i > 0 ? 'border-t-4 border-t-muted' : '',
                        ]"
                    >
                        <div v-if="editing" class="flex items-center gap-1">
                            <button type="button" data-drag class="cursor-grab touch-none p-1 text-muted-foreground" :aria-label="'Drag ' + r.name">
                                <GripVertical class="size-4" />
                            </button>
                            <input
                                type="checkbox"
                                class="size-4"
                                :checked="isShown(r)"
                                :aria-label="'Show ' + lineLabel(r)"
                                @change="toggleShown(r)"
                            />
                        </div>
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <div class="truncate text-sm">
                                    {{ r.name }}<span v-if="r.parent" class="text-muted-foreground"> · {{ r.parent }}</span>
                                </div>
                                <div v-if="editing" class="ml-auto flex shrink-0">
                                    <Button
                                        size="icon"
                                        variant="ghost"
                                        class="size-7"
                                        :disabled="!isShown(r) || i === 0"
                                        :aria-label="'Move ' + r.name + ' up'"
                                        @click="move(r, -1)"
                                        ><ChevronUp class="size-4"
                                    /></Button>
                                    <Button
                                        size="icon"
                                        variant="ghost"
                                        class="size-7"
                                        :disabled="!isShown(r) || i === shownLines.length - 1 || i + 1 === firstHidden"
                                        :aria-label="'Move ' + r.name + ' down'"
                                        @click="move(r, 1)"
                                        ><ChevronDown class="size-4"
                                    /></Button>
                                </div>
                            </div>
                            <div v-if="!editing" class="text-xs text-muted-foreground">
                                <template v-if="scheduleText(r)">{{ scheduleText(r) }} · </template>
                                <button
                                    type="button"
                                    class="underline decoration-dotted underline-offset-2 hover:text-foreground"
                                    @click="openOften(r)"
                                >
                                    {{ scheduleText(r) ? 'change' : 'How often?' }}
                                </button>
                                <template v-if="r.average"> · avg {{ money(r.average) }}/mo</template>
                                <span class="sm:hidden">
                                    <template v-if="r.average"> · </template>
                                    spent <Link :href="txLink(r.category_id)" class="underline">{{ money(r.spent) }}</Link>
                                    <template v-if="r.budget !== null">
                                        ·
                                        <span :class="left(r) < 0 ? 'text-red-600 dark:text-red-400' : ''">{{
                                            left(r) < 0 ? money(-left(r)) + ' over' : money(left(r)) + ' left'
                                        }}</span>
                                    </template>
                                </span>
                            </div>
                        </div>
                        <div :class="editing ? 'hidden sm:block' : 'relative'" class="relative">
                            <span class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">$</span>
                            <input
                                :value="typed(r)"
                                inputmode="decimal"
                                placeholder="—"
                                :aria-label="(r.frequency && r.frequency !== '1m' ? 'Budget per payment for ' : 'Monthly budget for ') + lineLabel(r)"
                                class="h-9 w-full rounded-md border border-input bg-background pl-6 pr-2 text-right text-sm tabular-nums focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                :class="saving === r.category_id ? 'opacity-50' : ''"
                                @change="save(r, $event)"
                                @keydown.enter="($event.target as HTMLInputElement).blur()"
                            />
                        </div>
                        <div class="hidden text-right text-sm tabular-nums sm:block">
                            <Link :href="txLink(r.category_id)" class="hover:underline">{{ money(r.spent) }}</Link>
                        </div>
                        <div
                            class="hidden text-right text-sm tabular-nums sm:block"
                            :class="r.budget !== null && left(r) < 0 ? 'text-red-600 dark:text-red-400' : 'text-muted-foreground'"
                        >
                            {{ r.budget === null ? '' : left(r) < 0 ? money(-left(r)) + ' over' : money(left(r)) }}
                        </div>
                        <div v-if="r.budget && !editing" class="col-span-full h-1 overflow-hidden rounded-full bg-muted">
                            <div class="h-full rounded-full" :class="barColor(r.spent, r.budget)" :style="{ width: pct(r.spent, r.budget) + '%' }" />
                        </div>
                        <form
                            v-if="often && often.id === r.category_id && !editing"
                            class="col-span-full mt-2 flex flex-col gap-3 rounded-md border bg-muted/40 p-3 text-sm"
                            @submit.prevent="saveOften()"
                        >
                            <p v-if="often.source" class="text-xs text-muted-foreground">
                                {{
                                    often.source === 'plan'
                                        ? 'Filled in from your Expense plan.'
                                        : 'Our guess from your past payments. Check it and press Save.'
                                }}
                            </p>
                            <div class="flex flex-wrap items-end gap-3">
                                <label class="flex flex-col gap-1">
                                    <span class="text-xs text-muted-foreground">How often</span>
                                    <NativeSelect v-model="often.frequency" class="h-9 w-auto">
                                        <option v-for="(name, key) in frequencies" :key="key" :value="key">{{ name }}</option>
                                    </NativeSelect>
                                </label>
                                <label class="flex flex-col gap-1">
                                    <span class="text-xs text-muted-foreground">{{
                                        often.frequency === '1m' ? 'Amount a month' : 'Amount of one payment'
                                    }}</span>
                                    <span class="relative">
                                        <span class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-muted-foreground">$</span>
                                        <input
                                            v-model="often.amount"
                                            inputmode="decimal"
                                            class="h-9 w-32 rounded-md border border-input bg-background pl-6 pr-2 text-right tabular-nums"
                                        />
                                    </span>
                                </label>
                                <label v-if="often.frequency !== '1m'" class="flex flex-col gap-1">
                                    <span class="text-xs text-muted-foreground">{{
                                        often.frequency.endsWith('w') ? 'Date of any one payment' : 'A date it is due'
                                    }}</span>
                                    <input v-model="often.due_on" type="date" class="h-9 rounded-md border border-input bg-background px-2" />
                                </label>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                <template v-if="often.frequency === '1m'">The same amount every month.</template>
                                <template v-else-if="often.frequency.endsWith('w')"
                                    >Each month expects one payment for every payment date that falls in it, so months with an extra payment expect it
                                    too.</template
                                >
                                <template v-else-if="often.due_on"
                                    >Only counts in the months it is due, starting from {{ monthName(often.due_on) }}. Other months leave it
                                    out.</template
                                >
                                <template v-else>Only counts in the months it is due.</template>
                            </p>
                            <p v-if="oftenError" class="text-xs text-red-600 dark:text-red-400">{{ oftenError }}</p>
                            <div class="flex gap-2">
                                <Button type="submit" size="sm" :disabled="saving === r.category_id">Save</Button>
                                <Button type="button" size="sm" variant="ghost" @click="often = null">Cancel</Button>
                            </div>
                        </form>
                    </li>
                </ul>
                <div
                    v-if="!editing && shownTotals.count < lines.length"
                    class="grid grid-cols-[1fr_auto] gap-x-4 border-t bg-muted/40 px-4 py-2 text-sm sm:grid-cols-[1fr_7rem_7rem_7rem]"
                >
                    <span class="text-muted-foreground">Lines shown</span>
                    <span class="text-right tabular-nums sm:hidden">{{ money(shownTotals.spent) }} of {{ money(shownTotals.budget) }}</span>
                    <span class="hidden text-right tabular-nums sm:block">{{ money(shownTotals.budget) }}</span>
                    <span class="hidden text-right tabular-nums sm:block">{{ money(shownTotals.spent) }}</span>
                    <span class="hidden sm:block" />
                </div>
            </Card>

            <Card v-if="notDue.length && !editing" class="overflow-hidden max-md:hidden">
                <button
                    type="button"
                    class="flex w-full items-center justify-between px-4 py-3 text-left text-sm"
                    :aria-expanded="showNotDue"
                    @click="showNotDue = !showNotDue"
                >
                    <span
                        ><span class="font-medium">Not due in {{ label.split(' ')[0] }}</span>
                        <span class="text-muted-foreground"> · {{ notDue.length }} {{ notDue.length === 1 ? 'line' : 'lines' }}</span></span
                    >
                    <ChevronDown class="size-4 transition-transform" :class="showNotDue ? 'rotate-180' : ''" />
                </button>
                <ul v-if="showNotDue" class="divide-y border-t">
                    <li v-for="r in notDue" :key="r.category_id" class="flex items-center justify-between gap-3 px-4 py-2 text-sm">
                        <span class="min-w-0">
                            <span class="block truncate"
                                >{{ r.name }}<span v-if="r.parent" class="text-muted-foreground"> · {{ r.parent }}</span></span
                            >
                            <span class="block text-xs text-muted-foreground"
                                >{{ scheduleText(r) }} ·
                                <button type="button" class="underline decoration-dotted underline-offset-2" @click="openOften(r)">
                                    change
                                </button></span
                            >
                        </span>
                        <span class="shrink-0 tabular-nums text-muted-foreground">{{ money(r.per_payment ?? 0) }}</span>
                    </li>
                </ul>
            </Card>

            <p class="text-sm text-muted-foreground max-md:hidden">
                Type an amount and press Enter to save it; clear it to remove the budget. Budgets repeat every month unless you press "How often?" to
                make one every 2 weeks, quarterly or yearly. Averages are from the three months before
                {{ label }}. Refunds count against spending. Income and transfers are left out.
            </p>
        </div>
        <PhoneBudgetSheet
            v-if="often && phoneLine"
            v-model="often"
            :line="phoneLine"
            :guess="guesses[phoneLine.category_id] ?? null"
            :frequencies="frequencies"
            :transactions-href="txLink(phoneLine.category_id)"
            :saving="saving !== null"
            :error="oftenError"
            @save="saveOften(() => (phoneLine = null))"
            @close="closeOnPhone"
        />
    </AppLayout>
</template>
