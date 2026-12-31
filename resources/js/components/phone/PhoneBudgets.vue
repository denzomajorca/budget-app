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

const showNotDue = ref(false);
const month = computed(() => props.monthLabel.split(' ')[0]);
const left = computed(() => props.totals.budget - props.totals.spent);
const width = (spent: number, budget: number) => (budget > 0 ? Math.max(0, Math.min(100, (spent / budget) * 100)) : spent > 0 ? 100 : 0) + '%';
const icon = (l: L) => categoryIcon((l.parent ? l.parent + ' › ' : '') + l.name);
function status(l: L) {
    if (l.budget === null) return money(l.spent) + ' spent';
    const rest = l.budget - l.spent;
    if (rest === 0) return l.spent ? 'All spent' : '';
    return rest < 0 ? money(-rest) + ' over' : money(rest) + ' left';
}
/** The main category, only when two lines share a name ("Insurance" under Auto and under Home). */
const shared = (l: L) => (l.parent && [...props.lines, ...props.notDue].some((x) => x !== l && x.name === l.name) ? ` (${l.parent})` : '');
const over = (l: L) => l.budget !== null && l.spent > l.budget;
</script>

<template>
    <div class="flex flex-col gap-4">
        <section class="rounded-2xl bg-card p-4">
            <div
                class="text-[calc(1.75rem*var(--text-scale))] font-bold tabular-nums leading-tight tracking-tight"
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
                <li v-for="l in lines" :key="l.category_id">
                    <button
                        type="button"
                        class="flex min-h-[3.25rem] w-full items-center gap-3 px-3.5 py-2 text-left active:bg-muted"
                        @click="emit('pick', l)"
                    >
                        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-primary/15 text-primary"
                            ><component :is="icon(l)" class="size-5" aria-hidden="true"
                        /></span>
                        <span class="min-w-0 flex-1">
                            <span class="flex items-baseline justify-between gap-2">
                                <span class="min-w-0 font-semibold leading-snug">{{ l.name + shared(l) }}</span>
                                <span
                                    class="shrink-0 font-semibold tabular-nums"
                                    :class="over(l) ? 'text-red-600 dark:text-red-400' : 'text-muted-foreground'"
                                    >{{ status(l) }}</span
                                >
                            </span>
                            <span v-if="l.budget !== null" class="mt-1.5 block h-2 overflow-hidden rounded-full bg-secondary">
                                <span
                                    class="block h-full rounded-full"
                                    :class="over(l) ? 'bg-red-600 dark:bg-red-400' : 'bg-primary'"
                                    :style="{ width: width(l.spent, l.budget) }"
                                />
                            </span>
                            <span v-else class="block text-sm text-muted-foreground">No budget. Tap to set one.</span>
                            <span v-if="scheduleText(l)" class="mt-1 block text-sm leading-snug text-muted-foreground">{{ scheduleText(l) }}</span>
                        </span>
                    </button>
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
