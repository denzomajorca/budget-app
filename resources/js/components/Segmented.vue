<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/** A row of choices with one picked: page tabs (links or tabs) and pickers such as "12 months". */
defineProps<{
    label: string;
    value: number | string;
    options: readonly { value: number | string; label: string; href?: string }[];
    tabs?: boolean;
}>();
const emit = defineEmits<{ pick: [value: number | string] }>();
const look = (on: boolean) => [
    'inline-flex items-center rounded px-3 py-1.5 md:h-[1.875rem] md:py-0',
    on ? 'bg-primary text-primary-foreground' : 'hover:bg-muted',
];
</script>

<template>
    <div
        class="inline-flex w-fit max-w-full flex-wrap rounded-md border p-0.5 text-sm print:hidden"
        :role="tabs ? 'tablist' : 'group'"
        :aria-label="label"
    >
        <template v-for="o in options" :key="o.value">
            <Link
                v-if="o.href"
                :href="o.href"
                :role="tabs ? 'tab' : undefined"
                :aria-selected="tabs ? value === o.value : undefined"
                :class="look(value === o.value)"
                >{{ o.label }}</Link
            >
            <button
                v-else
                type="button"
                :role="tabs ? 'tab' : undefined"
                :aria-selected="tabs ? value === o.value : undefined"
                :aria-pressed="tabs ? undefined : value === o.value"
                :class="look(value === o.value)"
                @click="emit('pick', o.value)"
            >
                {{ o.label }}
            </button>
        </template>
    </div>
</template>
