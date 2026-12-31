<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { centsToInput, money } from '@/lib/money';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    line: { name: string; parent: string | null; budget: number | null; spent: number; average: number };
    guess: { frequency: string; due_on: string | null; amount: number; source: 'plan' | 'history' } | null;
    frequencies: Record<string, string>;
    transactionsHref: string;
    saving: boolean;
    error: string | null;
}>();
const form = defineModel<{ id: number; frequency: string; due_on: string; amount: string; source: string | null }>({ required: true });
const emit = defineEmits<{ save: []; close: [] }>();

const monthly = computed(() => form.value.frequency === '1m');
/** Offered only while it would change something. */
const guess = computed(() => (props.guess && props.guess.frequency !== form.value.frequency ? props.guess : null));
function takeGuess() {
    const g = props.guess;
    if (g) form.value = { ...form.value, frequency: g.frequency, due_on: g.due_on ?? form.value.due_on, amount: centsToInput(g.amount) };
}
</script>

<template>
    <Dialog :open="true" @update:open="(o) => !o && emit('close')">
        <DialogContent class="max-h-[92dvh] overflow-y-auto" @open-auto-focus.prevent>
            <div>
                <DialogTitle class="pr-8 text-xl font-bold leading-tight">{{ line.name }}</DialogTitle>
                <DialogDescription class="mt-1">
                    {{ money(line.spent) }} spent<template v-if="line.average">, {{ money(line.average) }} a month on average</template>
                </DialogDescription>
            </div>
            <form class="grid gap-3" @submit.prevent="emit('save')">
                <label class="grid gap-1.5">
                    <span class="font-medium">{{ monthly ? 'Budget each month' : 'Amount of one payment' }}</span>
                    <Input v-model="form.amount" class="h-12 rounded-xl text-lg font-semibold tabular-nums" inputmode="decimal" placeholder="0.00" />
                </label>
                <label class="grid gap-1.5">
                    <span class="font-medium">How often</span>
                    <NativeSelect v-model="form.frequency" class="h-12 rounded-xl">
                        <option v-for="(name, key) in frequencies" :key="key" :value="key">{{ name }}</option>
                    </NativeSelect>
                </label>
                <label v-if="!monthly" class="grid gap-1.5">
                    <span class="font-medium">{{ form.frequency.endsWith('w') ? 'Date of any one payment' : 'A date it is due' }}</span>
                    <Input v-model="form.due_on" class="h-12 rounded-xl" type="date" />
                </label>
                <button v-if="guess" type="button" class="rounded-xl bg-secondary p-3 text-left text-sm" @click="takeGuess">
                    {{ guess.source === 'plan' ? 'Your Expense plan says' : 'Your past payments look like' }} {{ money(guess.amount) }},
                    {{ (frequencies[guess.frequency] ?? '').toLowerCase() }}. <span class="font-semibold text-primary">Use this</span>
                </button>
                <p v-if="error" class="text-sm text-red-600 dark:text-red-400">{{ error }}</p>
                <button
                    type="submit"
                    class="mt-1 h-[3.1rem] rounded-2xl bg-primary text-[calc(1.05rem*var(--text-scale))] font-bold text-primary-foreground disabled:opacity-40"
                    :disabled="saving"
                >
                    Save
                </button>
                <p class="text-center text-sm text-muted-foreground">Clear the amount to remove the budget.</p>
            </form>
            <Link :href="transactionsHref" class="flex h-11 items-center justify-center font-semibold text-primary">See the transactions</Link>
        </DialogContent>
    </Dialog>
</template>
