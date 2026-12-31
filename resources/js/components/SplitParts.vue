<script setup lang="ts">
import NativeSelect from '@/components/NativeSelect.vue';
import type { CategoryOption } from '@/components/TransactionDialog.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { groupByKind } from '@/lib/categories';
import { centsToInput, money, toCents } from '@/lib/money';
import { Plus, X } from 'lucide-vue-next';
import { computed, watch } from 'vue';

export interface Part {
    key: number;
    label: string;
    category_id: number | null;
    amount: string;
    /** Filled in for you with what's left, until you type in it. */
    auto: boolean;
}

const props = defineProps<{ total: number; categories: CategoryOption[] }>();
const parts = defineModel<Part[]>({ required: true });

const left = computed(() => props.total - parts.value.reduce((sum, p) => sum + toCents(p.amount), 0));

// The untouched part always holds the rest of the charge.
watch(
    [() => props.total, () => parts.value.map((p) => p.amount + p.auto).join('|')],
    () => {
        const rest = parts.value.find((p) => p.auto);
        if (!rest) return;
        const others = parts.value.reduce((sum, p) => sum + (p === rest ? 0 : toCents(p.amount)), 0);
        const cents = props.total - others;
        // Nothing typed yet: leave it empty instead of showing the whole charge.
        rest.amount = others > 0 && cents > 0 ? centsToInput(cents) : '';
    },
    { immediate: true },
);

function add() {
    const waiting = parts.value.some((p) => p.auto);
    parts.value.push({ key: Math.max(...parts.value.map((p) => p.key)) + 1, label: '', category_id: null, amount: '', auto: !waiting });
}
/** Take the amount straight from the field, so filling in the rest can't overwrite what you type. */
function typed(p: Part, e: Event) {
    p.auto = false;
    p.amount = (e.target as HTMLInputElement).value;
}
function remove(i: number) {
    parts.value.splice(i, 1);
}
</script>

<template>
    <div class="grid gap-3">
        <fieldset v-for="(p, i) in parts" :key="p.key" class="grid gap-2 rounded-lg border p-3">
            <legend class="sr-only">Part {{ i + 1 }}</legend>
            <div class="flex items-center gap-2">
                <Input
                    v-model="p.label"
                    class="min-w-0 flex-1"
                    maxlength="255"
                    :placeholder="i === 0 ? 'Name, like YouTube' : 'Name (optional)'"
                    :aria-label="`Part ${i + 1} name`"
                />
                <Input
                    v-model="p.amount"
                    class="w-28 shrink-0 text-right tabular-nums"
                    inputmode="decimal"
                    placeholder="0.00"
                    :aria-label="`Part ${i + 1} amount`"
                    @input="typed(p, $event)"
                />
                <Button
                    v-if="parts.length > 2"
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="-mr-1 shrink-0 text-muted-foreground"
                    :aria-label="`Remove part ${i + 1}`"
                    @click="remove(i)"
                    ><X class="size-4"
                /></Button>
            </div>
            <NativeSelect v-model="p.category_id" :aria-label="`Part ${i + 1} category`">
                <option :value="null">Uncategorized</option>
                <optgroup v-for="g in groupByKind(categories)" :key="g.kind" :label="g.title">
                    <option v-for="c in g.options" :key="c.id" :value="c.id">{{ c.parent_id ? ' ' : '' }}{{ c.label }}</option>
                </optgroup>
            </NativeSelect>
        </fieldset>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <Button type="button" variant="outline" size="sm" @click="add"><Plus class="size-4" />Add a part</Button>
            <p class="text-sm tabular-nums" :class="left === 0 ? 'text-muted-foreground' : 'text-red-600 dark:text-red-400'" role="status">
                <template v-if="left === 0">Adds up to {{ money(total) }}</template>
                <template v-else-if="left > 0">{{ money(left) }} left to assign</template>
                <template v-else>{{ money(-left) }} too much</template>
            </p>
        </div>
    </div>
</template>
