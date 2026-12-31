<script setup lang="ts" generic="L extends PhoneLine">
import { categoryIcon } from '@/lib/categoryIcons';
import { money } from '@/lib/money';
import { ChevronDown } from 'lucide-vue-next';
import { computed, ref } from 'vue';

export interface PhoneLine {
    category_id: number;
    name: string;
    parent: string | null;
    budget: number | null;
    spent: number;
    per_payment: number | null;
}

const props = defineProps<{
    lines: L[];
    notDue: L[];
    totals: { budget: number; spent: number; unbudgeted: number };
    daysLeft: number | null;
    monthLabel: string;
    editing: boolean;
    scheduleText: (l: L) => string | null;
    nextDue: (l: L) => string | null;
}>();
const emit = defineEmits<{ pick: [line: L] }>();

/** One row per main category, in the order its first line has; tapping it opens its subcategories. */
const groups = computed(() => {
    const map = new Map<string, L[]>();
    for (const l of props.lines) {
        const name = l.parent ?? l.name;
        map.set(name, [...(map.get(name) ?? []), l]);
    }
    return [...map].map(([name, lines]) => {
        const budgeted = lines.filter((l) => l.budget !== null);
        return {
            name,
            lines,
            single: lines.length === 1 && lines[0].parent === null,
            total: {
                budget: budgeted.length ? budgeted.reduce((s, l) => s + (l.budget ?? 0), 0) : null,
                spent: lines.reduce((s, l) => s + l.spent, 0),
            },
        };
    });
});
const opened = ref<string[]>([]);
const toggle = (name: string) => (opened.value = opened.value.includes(name) ? opened.value.filter((n) => n !== name) : [...opened.value, name]);

const showNotDue = ref(false);
const month = computed(() => props.monthLabel.split(' ')[0]);
const left = computed(() => props.totals.budget - props.totals.spent);
const width = (spent: number, budget: number) => (budget > 0 ? Math.max(0, Math.min(100, (spent / budget) * 100)) : spent > 0 ? 100 : 0) + '%';
type Sums = { budget: number | null; spent: number };
function status(l: Sums) {
    if (l.budget === null) return money(l.spent) + ' spent';
    const rest = l.budget - l.spent;
    if (rest === 0) return l.spent ? 'All spent' : '';
    return rest < 0 ? money(-rest) + ' over' : money(rest) + ' left';
}
/** The main category, only when two lines share a name ("Insurance" under Auto and under Home). */
const shared = (l: L) => (l.parent && [...props.lines, ...props.notDue].some((x) => x !== l && x.name === l.name) ? ` (${l.parent})` : '');
const over = (l: Sums) => l.budget !== null && l.spent > l.budget;
</script>

<template>
    <div class="flex flex-col gap-4">
        <section class="rounded-2xl bg-card p-4">
            <div
                class="text-[calc(1.55rem*var(--text-scale))] font-bold tabular-nums leading-tight tracking-tight"
                :class="left < 0 ? 'text-red-600 dark:text-red-400' : ''"
            >
                {{ money(Math.abs(left)) }} {{ left < 0 ? 'over' : 'left' }}
            </div>
            <div class="tabular-nums text-muted-foreground">{{ money(totals.spent) }} spent of {{ money(totals.budget) }}</div>
            <div class="mt-3 h-2.5 overflow-hidden rounded-full bg-secondary">
                <div
                    class="h-full rounded-full"
                    :class="left < 0 ? 'bg-red-600 dark:bg-red-400' : 'bg-primary'"
                    :style="{ width: width(totals.spent, totals.budget) }"
                />
            </div>
            <div v-if="daysLeft || totals.unbudgeted" class="mt-2 text-sm text-muted-foreground">
                <template v-if="daysLeft">{{ daysLeft }} {{ daysLeft === 1 ? 'day' : 'days' }} left this month. </template>
                <template v-if="totals.unbudgeted">{{ money(totals.unbudgeted) }} of the spending has no budget.</template>
            </div>
        </section>

        <template v-if="!editing">
            <ul v-if="lines.length" class="divide-y overflow-hidden rounded-2xl bg-card">
                <li v-for="(g, i) in groups" :key="g.name">
                    <button
                        type="button"
                        class="flex min-h-[3.25rem] w-full items-center gap-3 px-3.5 py-2 text-left active:bg-muted"
                        :aria-expanded="g.single ? undefined : opened.includes(g.name)"
                        :aria-controls="g.single ? undefined : 'budget-group-' + i"
                        @click="g.single ? emit('pick', g.lines[0]) : toggle(g.name)"
                    >
                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                            ><component :is="categoryIcon(g.name)" class="size-5" aria-hidden="true"
                        /></span>
                        <span class="min-w-0 flex-1">
                            <span class="flex items-baseline justify-between gap-2">
                                <span class="min-w-0 font-semibold leading-snug">{{ g.name }}</span>
                                <span
                                    class="shrink-0 font-semibold tabular-nums"
                                    :class="over(g.total) ? 'text-red-600 dark:text-red-400' : 'text-muted-foreground'"
                                    >{{ status(g.total) }}</span
                                >
                            </span>
                            <span v-if="g.total.budget !== null" class="mt-1.5 block h-2 overflow-hidden rounded-full bg-secondary">
                                <span
                                    class="block h-full rounded-full"
                                    :class="over(g.total) ? 'bg-red-600 dark:bg-red-400' : 'bg-primary'"
                                    :style="{ width: width(g.total.spent, g.total.budget) }"
                                />
                            </span>
                            <span v-if="g.single && scheduleText(g.lines[0])" class="mt-1 block text-sm leading-snug text-muted-foreground">{{
                                scheduleText(g.lines[0])
                            }}</span>
                        </span>
                        <ChevronDown
                            v-if="!g.single"
                            class="size-5 shrink-0 text-muted-foreground transition-transform"
                            :class="opened.includes(g.name) ? 'rotate-180' : ''"
                            aria-hidden="true"
                        />
                    </button>
                    <ul v-if="!g.single && opened.includes(g.name)" :id="'budget-group-' + i" class="divide-y border-t bg-muted/50">
                        <li v-for="l in g.lines" :key="l.category_id">
                            <button
                                type="button"
                                class="flex min-h-[2.9rem] w-full flex-col justify-center py-2 pl-[3.75rem] pr-3.5 text-left active:bg-muted"
                                @click="emit('pick', l)"
                            >
                                <span class="flex w-full items-baseline justify-between gap-2">
                                    <span class="min-w-0 font-medium leading-snug">{{ l.name }}</span>
                                    <span
                                        class="shrink-0 tabular-nums"
                                        :class="over(l) ? 'text-red-600 dark:text-red-400' : 'text-muted-foreground'"
                                        >{{ status(l) }}</span
                                    >
                                </span>
                                <span v-if="l.budget !== null" class="text-sm leading-snug text-muted-foreground"
                                    >{{ money(l.spent) }} of {{ money(l.budget) }}</span
                                >
                                <span v-else class="text-sm leading-snug text-muted-foreground">No budget. Tap to set one.</span>
                                <span v-if="scheduleText(l)" class="text-sm leading-snug text-muted-foreground">{{ scheduleText(l) }}</span>
                            </button>
                        </li>
                    </ul>
                </li>
            </ul>
            <p v-else class="rounded-2xl bg-card p-4 text-muted-foreground">
                No lines to show for {{ monthLabel }}. Tap "Choose and arrange lines" to pick the ones you want.
            </p>

            <section v-if="notDue.length" class="overflow-hidden rounded-2xl bg-card">
                <button
                    type="button"
                    class="flex min-h-[3.2rem] w-full items-center justify-between px-3.5 text-left font-semibold"
                    :aria-expanded="showNotDue"
                    @click="showNotDue = !showNotDue"
                >
                    Not due in {{ month }} ({{ notDue.length }})
                    <ChevronDown class="size-5 text-muted-foreground transition-transform" :class="showNotDue ? 'rotate-180' : ''" />
                </button>
                <ul v-if="showNotDue" class="divide-y border-t">
                    <li v-for="l in notDue" :key="l.category_id">
                        <button type="button" class="flex w-full items-center justify-between gap-3 px-3.5 py-2 text-left" @click="emit('pick', l)">
                            <span class="min-w-0">
                                <span class="block font-semibold">{{ l.name + shared(l) }}</span>
                                <span v-if="nextDue(l)" class="block text-sm text-muted-foreground">Next in {{ nextDue(l) }}</span>
                            </span>
                            <span class="shrink-0 tabular-nums text-muted-foreground">{{ money(l.per_payment ?? 0) }}</span>
                        </button>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
